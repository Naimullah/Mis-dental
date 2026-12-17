<?php

namespace App\Http\Requests;

use App\Models\Users\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Authorizes account create and update and checks the input's shape. The field rules stay in
 * PlatformAccounts, so direct service calls are held to them too.
 */
class SaveUserAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $scope = $this->routeIs('platform.tenants.clinic-users.*') || $this->routeIs('clinic.users.*') || $this->routeIs('clinic.branches.users.*') ? 'clinic' : 'platform';
        $account = $this->route('account');

        return $account instanceof User
            ? $this->user()->can('update', [$account, $scope])
            : $this->user()->can('create', [User::class, $scope]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return array_fill_keys([
            'username', 'email', 'name', 'scope', 'locale_code',
            'password', 'password_confirmation',
        ], ['sometimes', 'nullable', 'string']);
    }
}
