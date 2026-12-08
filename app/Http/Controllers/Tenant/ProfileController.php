<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-service account page for the authenticated tenant user: update own
 * email (and name, only for users holding `users.manage`) and change own
 * password. Distinct from
 * Tenant\Admin\UserController, which manages other employees'
 * accounts (name/email/role/status) and is gated by `can:users.manage` - this one
 * is open to every authenticated tenant user managing themselves, so it
 * carries no role gate (see routes/tenant-profile.php).
 */
class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        // Eager-load the role relation onto the same User instance that
        // HandleInertiaRequests shares as `auth.user`, so the page can read
        // `auth.user.role` (needed to decide whether the sidebar's ADMIN
        // group renders) without a separate prop - same approach as
        // Tenant\DashboardController.
        $request->user('web')->loadMissing('role');

        return Inertia::render('Tenant/Profile/Edit', [
            'user' => $request->user('web')->only(['id', 'name', 'email']),
            'canEditName' => $this->canEditName($request),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        $canEditName = $this->canEditName($request);

        // Only users who may manage users (owner / admins) can change a name,
        // their own included. For everyone else the submitted name is
        // ignored and the stored one is kept; the page never sends it.
        $rules = [
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)],
        ];

        if ($canEditName) {
            $rules['name'] = ['required', 'string', 'max:255'];
        }

        $data = $request->validate($rules);

        if ($canEditName) {
            $user->name = $data['name'];
        }

        $user->email = $data['email'];
        $user->save();

        return redirect()->route('tenant.profile.edit')->with('status', 'Profile updated.');
    }

    /**
     * Name changes follow the same permission that guards the admin
     * user-management screen (`users.manage`); the owner always passes.
     */
    private function canEditName(Request $request): bool
    {
        return $request->user('web')->can('users.manage');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user('web');
        $user->password = $data['password'];
        $user->save();

        return redirect()->route('tenant.profile.edit')->with('status', 'Password updated.');
    }
}
