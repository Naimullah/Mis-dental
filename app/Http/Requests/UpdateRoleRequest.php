<?php

namespace App\Http\Requests;

use App\Models\Roles\Role;
use App\Services\Roles\RoleWriteAudit;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Authorizes a role rename. Checks the input's shape; the field rules stay in RoleService, so direct calls
 * are held to them too.
 */
class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = $this->route('role');

        return $role instanceof Role && ($this->user()?->can('update', $role) ?? false);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return array_fill_keys(['name'], ['sometimes', 'nullable', 'string']);
    }

    protected function failedValidation(Validator $validator): void
    {
        // A refusal here never reaches the service, so it is recorded here.
        app(RoleWriteAudit::class)->refused($this->user(), $this->route('role')?->getKey(), 'invalid_role_input');

        parent::failedValidation($validator);
    }
}
