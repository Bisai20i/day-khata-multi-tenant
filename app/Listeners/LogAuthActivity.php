<?php

namespace App\Listeners;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes tenant-user sign-ins, sign-outs and failed sign-ins into the tenant
 * activity log (IRD requirement 6(Ga) - the audit trail must include login and
 * logout).
 *
 * Registered by Laravel's default event discovery of app/Listeners (the
 * handle() type-hint lists the three events); there is deliberately no
 * explicit Event::listen() for it, which would double-register it.
 *
 * Rows use subject_type = User and subject_id = the account concerned
 * (activity_logs.subject_* are NOT NULL; a failed attempt against an email
 * that matches no account uses subject_id 0). Actions: login, logout,
 * login_failed, impersonation_login, impersonation_logout. A deactivated
 * account that passes the password check is logged as login_failed (reason
 * account_inactive) and its immediate forced logout is not logged. ip_address / user_agent / source / user_name come from
 * ActivityLog's creating hook.
 *
 * Privacy: a failed attempt stores only the submitted email (trimmed, capped).
 * The credentials array is never copied - the password is not read at all.
 *
 * Only the tenant 'web' guard inside an initialized tenant is logged; the
 * platform-admin guard and anything outside a tenant are ignored. A logging
 * failure is reported and swallowed so it can never break sign-in or sign-out.
 */
class LogAuthActivity
{
    private const GUARD = 'web';

    private const REFUSED_REQUEST_ATTRIBUTE = 'auth_activity.refused_user_id';

    /**
     * Session flag set on a platform-admin impersonation sign-in. Public so
     * ActivityLog::fillContext() can label every row written during that
     * session (ird.md 16.10 T-N5(b)).
     */
    public const IMPERSONATED_SESSION_KEY = 'auth_activity.impersonated';

    public function handle(Login|Logout|Failed $event): void
    {
        if ($event->guard !== self::GUARD || ! tenancy()->initialized) {
            return;
        }

        try {
            match (true) {
                $event instanceof Login => $this->recordLogin($event),
                $event instanceof Logout => $this->recordLogout($event),
                default => $this->recordFailure($event),
            };
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function recordLogin(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $userId = (int) $user->getKey();

        if ($this->isImpersonationRequest()) {
            $this->markImpersonatedSession(true);

            $this->write(
                'impersonation_login',
                $userId,
                $userId,
                'Platform admin impersonation: signed in as '.$user->email,
                [
                    'impersonated_by' => 'platform_admin',
                    'platform_audit_action' => 'tenant.impersonate',
                ],
            );

            return;
        }

        $this->markImpersonatedSession(false);

        // AuthenticatedSessionController::store() fires Login from attempt()
        // and only afterwards rejects a deactivated account (then logs it
        // out). Record that as a refused sign-in, not a successful one, and
        // remember it so the immediate Logout is not logged as a sign-out.
        if ($this->isTenantLoginSubmission() && ! $user->isActive()) {
            request()->attributes->set(self::REFUSED_REQUEST_ATTRIBUTE, $userId);

            $email = Str::limit(trim((string) $user->email), 190, '');

            $this->write(
                'login_failed',
                null,
                $userId,
                'Sign-in refused: account inactive',
                ['email' => $email === '' ? null : $email, 'reason' => 'account_inactive'],
                $email === '' ? null : $email,
            );

            return;
        }

        $this->write('login', $userId, $userId, 'Signed in', [
            'remember' => (bool) $event->remember,
        ]);
    }

    private function recordLogout(Logout $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $userId = (int) $user->getKey();

        if (request()->attributes->get(self::REFUSED_REQUEST_ATTRIBUTE) === $userId) {
            return;
        }

        if ($this->isImpersonatedSession()) {
            $this->write(
                'impersonation_logout',
                $userId,
                $userId,
                'Platform admin impersonation ended: signed out '.$user->email,
                ['impersonated_by' => 'platform_admin'],
            );

            return;
        }

        $this->write('logout', $userId, $userId, 'Signed out');
    }

    /**
     * The impersonation sign-in is only reachable through the signed
     * tenant.impersonate route (ImpersonationController::login).
     */
    private function isImpersonationRequest(): bool
    {
        return request()->routeIs('tenant.impersonate');
    }

    private function isTenantLoginSubmission(): bool
    {
        return request()->routeIs('tenant.login.store');
    }

    private function isImpersonatedSession(): bool
    {
        return request()->hasSession() && request()->session()->get(self::IMPERSONATED_SESSION_KEY) === true;
    }

    /**
     * The platform admin signs in on another domain, so no admin identity is
     * available here; the session flag only lets the later logout be labelled
     * (it survives session()->regenerate() and dies with invalidate()).
     */
    private function markImpersonatedSession(bool $impersonated): void
    {
        if (! request()->hasSession()) {
            return;
        }

        if ($impersonated) {
            request()->session()->put(self::IMPERSONATED_SESSION_KEY, true);
        } else {
            request()->session()->forget(self::IMPERSONATED_SESSION_KEY);
        }
    }

    /**
     * Only the submitted email is read from the credentials; the actor is not
     * authenticated, so user_id stays null and user_name carries the email.
     */
    private function recordFailure(Failed $event): void
    {
        $credentials = is_array($event->credentials) ? $event->credentials : [];
        $email = $credentials['email'] ?? null;
        $email = is_string($email) ? Str::limit(trim($email), 190, '') : '';

        $subjectId = $event->user instanceof User ? (int) $event->user->getKey() : 0;

        $this->write(
            'login_failed',
            null,
            $subjectId,
            $email === '' ? 'Failed sign-in attempt' : 'Failed sign-in attempt for '.$email,
            ['email' => $email === '' ? null : $email],
            $email === '' ? null : $email,
        );
    }

    /**
     * @param  array<string, mixed>|null  $changes
     */
    private function write(string $action, ?int $userId, int $subjectId, string $description, ?array $changes = null, ?string $userName = null): void
    {
        ActivityLog::create([
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => (new User)->getMorphClass(),
            'subject_id' => $subjectId,
            'description' => Str::limit($description, 250),
            'changes' => $changes,
            'user_name' => $userName,
        ]);
    }
}
