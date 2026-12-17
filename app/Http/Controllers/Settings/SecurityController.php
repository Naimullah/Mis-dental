<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Users\SessionRevocation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(Request $request): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['twoFactorPending'] = $request->user()->two_factor_secret !== null && ! $props['twoFactorEnabled'];
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
            $props['twoFactorUrls'] = [
                'enable' => route('two-factor.enable', absolute: false),
                'confirm' => route('two-factor.confirm', absolute: false),
                'disable' => route('two-factor.disable', absolute: false),
                'qr' => route('two-factor.qr-code', absolute: false),
                'recovery' => route('two-factor.recovery-codes', absolute: false),
            ];
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        DB::transaction(function () use ($request, $user): void {
            // Other sessions and remember cookies end with the old password; this session stays.
            $user->forceFill([
                'password' => $request->password,
                'password_change_required' => false,
                'remember_token' => Str::random(60),
            ])->saveOrFail();
            app(SessionRevocation::class)->purge($user, $request->session()->getId());
            app(AuditTrail::class)->record('user.password_updated', 'user', $user->id, $user);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
