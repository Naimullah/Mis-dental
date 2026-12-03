<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UserAccountStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $scope = $this->routeIs('platform.tenants.clinic-users.*') ? 'clinic' : 'platform';
        $account = $this->route('account');

        return $account instanceof User && $this->user()->can('update', [$account, $scope]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['is_active' => ['required', 'boolean']];
    }
}
