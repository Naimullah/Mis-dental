<?php

namespace App\Http\Requests;

use App\Concerns\PasswordValidationRules;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Foundation\Http\FormRequest;

class ResetClinicUserPasswordRequest extends FormRequest
{
    use PasswordValidationRules;

    public function authorize(): bool
    {
        return $this->route('account') instanceof User
            && $this->route('account')->scope === 'clinic'
            && $this->user()->can(Permission::MANAGE_CLINIC_USERS);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'password' => $this->passwordRules(),
        ];
    }
}
