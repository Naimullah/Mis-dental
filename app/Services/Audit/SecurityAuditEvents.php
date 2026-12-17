<?php

namespace App\Services\Audit;

use App\Models\Users\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Verified;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Throwable;

final class SecurityAuditEvents
{
    public function __construct(private readonly AuditTrail $trail) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, function (Login $event): void {
            if ($event->guard === 'web' && $event->user instanceof User) {
                $user = $event->user;
                try {
                    DB::transaction(function () use ($user): void {
                        $active = User::query()->whereKey($user->id)->where('is_active', true);
                        if (DB::getDriverName() === 'sqlite') {
                            $found = $active->update(['last_login_at' => now()]) === 1;
                        } else {
                            $found = $active->lockForUpdate()->first(['id']) !== null;
                            if ($found) {
                                $active->update(['last_login_at' => now()]);
                            }
                        }
                        if (! $found) {
                            throw ValidationException::withMessages(['email' => __('auth.failed')]);
                        }
                        $this->trail->record('auth.login', 'user', $user->id, $user, source: 'auth');
                    });
                } catch (Throwable $exception) {
                    Auth::guard('web')->logoutCurrentDevice();
                    throw $exception;
                }
            }
        });
        $events->listen(Failed::class, function (Failed $event): void {
            if ($event->guard === 'web') {
                $user = $event->user instanceof User ? $event->user : null;
                $this->trail->record('auth.login', 'user', $user?->id, result: 'failure', source: 'auth', scope: $user?->scope);
            }
        });

        // Recorded after the guard has cleared the session, so a failing audit store is reported
        // rather than turning sign-out into an error.
        $events->listen(Logout::class, function (Logout $event): void {
            if ($event->guard === 'web' && $event->user instanceof User) {
                $user = $event->user;
                try {
                    $this->trail->record('auth.logout', 'user', $user->id, $user, source: 'auth', scope: $user->scope);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });

        foreach ([
            TwoFactorAuthenticationFailed::class => ['auth.mfa', 'failure'],
            TwoFactorAuthenticationEnabled::class => ['user.mfa_enabled', 'success'],
            TwoFactorAuthenticationConfirmed::class => ['user.mfa_confirmed', 'success'],
            TwoFactorAuthenticationDisabled::class => ['user.mfa_disabled', 'success'],
            RecoveryCodesGenerated::class => ['user.recovery_codes_regenerated', 'success'],
            RecoveryCodeReplaced::class => ['user.recovery_code_used', 'success'],
            PasskeyRegistered::class => ['user.passkey_registered', 'success'],
            PasskeyDeleted::class => ['user.passkey_deleted', 'success'],
            Verified::class => ['user.email_verified', 'success'],
        ] as $eventClass => [$action, $result]) {
            $events->listen($eventClass, function (object $event) use ($action, $result): void {
                if (($event->user ?? null) instanceof User) {
                    $user = $event->user;
                    $this->trail->record($action, 'user', $user->id, $result === 'success' ? $user : null, $result, 'auth', scope: $user->scope);
                }
            });
        }
    }
}
