<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Models\UserBranchMembership;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $user->fill($request->validated());

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if ($user->isDirty()) {
            DB::transaction(function () use ($user): void {
                $user->saveOrFail();
                app(AuditTrail::class)->record('user.profile_updated', 'user', $user->id, $user);
            });
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        // The owner controls role assignments, so the account cannot remove itself.
        if ($user->id === config('role-permissions.owner_user_id')) {
            throw ValidationException::withMessages(['password' => __('The platform owner account cannot be deleted.')]);
        }
        // Membership history keeps pointing at the account, so it can be deactivated but not deleted.
        if (UserBranchMembership::query()->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['password' => __('This account has branch memberships and cannot be deleted.')]);
        }
        if (DB::table('employees')->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['password' => __('This account is linked to an employee record and cannot be deleted.')]);
        }
        if (DB::table('user_branch_roles')->where('assigned_by', $user->id)->exists()) {
            throw ValidationException::withMessages(['password' => __('This account assigned branch roles and cannot be deleted.')]);
        }
        if (DB::table('cross_border_access_approvals')->where('requested_by', $user->id)->orWhere('approved_by', $user->id)->exists()) {
            throw ValidationException::withMessages(['password' => __('This account is named in cross-border approvals and cannot be deleted.')]);
        }
        if (DB::table('subscription_events')->where('actor_user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['password' => __('This account appears in subscription history and cannot be deleted.')]);
        }
        DB::transaction(function () use ($user): void {
            $user->deleteOrFail();
            app(AuditTrail::class)->record('user.deleted', 'user', $user->id, $user);
        });
        Auth::logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }
}
