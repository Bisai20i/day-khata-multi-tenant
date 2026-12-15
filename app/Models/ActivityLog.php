<?php

namespace App\Models;

use App\Listeners\LogAuthActivity;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * A single append-only audit-trail row, written by ActivityLogObserver (see
 * app/Providers/AppServiceProvider.php for which models are observed) and by
 * a handful of explicit ActivityLog::create() / ActivityLog::record() calls.
 *
 * Append-only is enforced (IRD Phase 2, T-L4): the `updating` and `deleting`
 * model events throw, so no Eloquent update(), save() of a changed row or
 * delete() can alter the trail. Known limitation: query-builder writes
 * (DB::table('activity_logs')->update(...), ActivityLog::query()->delete(),
 * the 2026_09_30 secret-redaction migration) bypass model events and are
 * therefore not blocked - keep those to vetted migrations only.
 *
 * On create, any of ip_address / user_agent / source / user_name the caller
 * left empty is filled from the current context (see fillContext()).
 */
#[Fillable(['user_id', 'action', 'subject_type', 'subject_id', 'description', 'changes', 'old_values', 'ip_address', 'user_agent', 'source', 'user_name'])]
class ActivityLog extends Model
{
    /**
     * No updated_at column exists (this is an append-only log), so Eloquent is
     * told not to write one. created_at is still stamped by Eloquent with
     * now() in the app timezone (Asia/Kathmandu); the migration's useCurrent()
     * default is only a fallback for a raw insert that omits it.
     */
    const UPDATED_AT = null;

    /**
     * `source` of a row written over HTTP while a platform admin is signed in
     * as a tenant user through impersonation (ird.md 16.10 T-N5(b)). The
     * row's user_id/user_name stay the impersonated user, as before; this
     * label says a platform admin was really at the keyboard.
     */
    public const SOURCE_IMPERSONATION = 'http:impersonation';

    protected static function booted(): void
    {
        static::creating(function (ActivityLog $log): void {
            $log->fillContext();
        });

        static::updating(function (): never {
            throw new LogicException('Activity log rows are append-only.');
        });

        static::deleting(function (): never {
            throw new LogicException('Activity log rows are append-only.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'old_values' => 'array',
        ];
    }

    /**
     * Preferred entry point for new code. The actor defaults to the 'web'
     * guard's user (this app's explicit-guard convention); null there means
     * system/console.
     *
     * @param  array<string, mixed>|null  $changes
     * @param  array<string, mixed>|null  $oldValues
     */
    public static function record(string $action, Model $subject, string $description, ?array $changes = null, ?array $oldValues = null, ?int $userId = null): self
    {
        return static::create([
            'user_id' => $userId ?? Auth::guard('web')->id(),
            'action' => $action,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'description' => Str::limit($description, 250),
            'changes' => $changes,
            'old_values' => $oldValues,
        ]);
    }

    /**
     * The actor who triggered this activity. Null means system/console
     * (e.g. a seeder or an artisan command run without an authenticated
     * tenant user).
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The model this activity happened to.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Fills whichever context columns the caller left empty. A request with a
     * resolved route counts as HTTP even inside a console process (feature
     * tests, Octane); otherwise a console process is tagged with its artisan
     * command. Never throws: a failure here must not break the save being
     * logged.
     */
    private function fillContext(): void
    {
        try {
            $isHttp = ! app()->runningInConsole() || (app()->bound('request') && request()->route() !== null);

            if ($isHttp) {
                if (blank($this->ip_address)) {
                    $ip = request()->ip();
                    $this->ip_address = $ip === null ? null : Str::limit($ip, 45, '');
                }

                if (blank($this->user_agent)) {
                    $agent = request()->userAgent();
                    $this->user_agent = blank($agent) ? null : Str::limit($agent, 252);
                }

                if (blank($this->source)) {
                    $this->source = $this->isImpersonatedSession() ? self::SOURCE_IMPERSONATION : 'http';
                }
            } elseif (blank($this->source)) {
                $command = $_SERVER['argv'][1] ?? 'unknown';
                $this->source = Str::limit('console:'.(is_string($command) ? $command : 'unknown'), 100, '');
            }
        } catch (Throwable) {
            // Context is best-effort; the row itself must still be written.
        }

        if (blank($this->user_name) && $this->user_id !== null) {
            $this->user_name = $this->actorName((int) $this->user_id);
        }
    }

    /**
     * Whether the current request belongs to a platform-admin impersonation
     * session (the flag LogAuthActivity sets on the signed impersonation
     * sign-in and clears on any ordinary sign-in).
     */
    private function isImpersonatedSession(): bool
    {
        return request()->hasSession()
            && request()->session()->get(LogAuthActivity::IMPERSONATED_SESSION_KEY) === true;
    }

    /**
     * The actor's current name, frozen onto the row. A plain query (no model
     * events, no global scopes), so it cannot recurse back into logging.
     */
    private function actorName(int $userId): ?string
    {
        try {
            $name = User::withoutGlobalScopes()->whereKey($userId)->value('name');

            return is_string($name) && $name !== '' ? Str::limit($name, 252) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
