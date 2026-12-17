<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\Localization\Locale;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Users\SessionRevocation;
use App\Services\Users\UserChangeAudit;
use DateTimeZone;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    private const PREFERENCES = ['preferred_calendar_code', 'preferred_numbering_system_code', 'preferred_time_zone'];

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        $locale = Locale::find(app()->getLocale());

        return Inertia::render('settings/profile', [
            'preferences' => $request->user()->only(self::PREFERENCES),
            'preferenceOptions' => [
                'preferred_calendar_code' => config('locale_options.calendars'),
                'preferred_numbering_system_code' => config('locale_options.numbering_systems'),
                'preferred_time_zone' => DateTimeZone::listIdentifiers(),
            ],
            'presentationDefaults' => [
                'calendar' => $locale?->default_calendar_code,
                'numberingSystem' => $locale?->default_numbering_system_code,
            ],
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
        $before = UserChangeAudit::snapshot($user);
        $user->fill($request->safe()->except(self::PREFERENCES));
        $user->forceFill($request->safe()->only(self::PREFERENCES));

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if ($user->isDirty()) {
            try {
                DB::transaction(function () use ($user, $before): void {
                    $user->saveOrFail();
                    $id = app(AuditTrail::class)->record('user.profile_updated', 'user', $user->id, $user);
                    UserChangeAudit::record($id, $before, $user);
                });
            } catch (UniqueConstraintViolationException) {
                // Another account took the address after validation; email is the only unique field here.
                throw ValidationException::withMessages(['email' => __('The :attribute has already been taken.', [
                    'attribute' => __('Email address'),
                ])]);
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Close the user's account while preserving its history.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        DB::transaction(function () use ($request, $user): void {
            $account = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($account->is_active, 403);

            if ($account->id === config('role-permissions.owner_user_id')) {
                throw ValidationException::withMessages(['password' => __('The platform owner account cannot be closed.')]);
            }

            if (! Hash::check($request->validated('password'), $account->getAuthPassword())) {
                throw ValidationException::withMessages(['password' => __('The password you entered is incorrect.')]);
            }

            $account->forceFill(['is_active' => false, 'remember_token' => null])->saveOrFail();
            app(AuditTrail::class)->record('user.account_closed', 'user', $account->id, $account);

            $account->passkeys()->delete();
            Password::broker()->deleteToken($account);

            app(SessionRevocation::class)->purge($account);
        });

        Auth::logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }
}
