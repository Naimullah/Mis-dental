<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Users\SessionRevocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        DB::transaction(function () use ($user, $input): void {
            $user->forceFill([
                'password' => $input['password'],
                'password_change_required' => false,
                'remember_token' => Str::random(60),
            ])->saveOrFail();
            app(SessionRevocation::class)->purge($user);
            app(AuditTrail::class)->record('user.password_reset', 'user', $user->id, scope: $user->scope);
        });
    }
}
