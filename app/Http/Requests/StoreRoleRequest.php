<?php

namespace App\Http\Requests;

use App\Models\Roles\Role;
use App\Services\Roles\RoleWriteAudit;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Authorizes role creation. Checks the input's shape; the field rules stay in RoleService, so direct calls
 * are held to them too.
 */
class StoreRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Role::class) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return array_fill_keys(['code', 'name', 'scope'], ['sometimes', 'nullable', 'string']);
    }

    protected function failedValidation(Validator $validator): void
    {
        // A refusal here never reaches the service, so it is recorded here.
        app(RoleWriteAudit::class)->refused($this->user(), null, 'invalid_role_input');

        parent::failedValidation($validator);
    }
}
