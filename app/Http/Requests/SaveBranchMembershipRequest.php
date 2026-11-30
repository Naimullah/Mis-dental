<?php

namespace App\Http\Requests;

use App\Services\Clinics\BranchMembershipService;
use Illuminate\Foundation\Http\FormRequest;

/** T04.01: granting takes a user and a start; editing may only change the end and the primary flag. */
class SaveBranchMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $granting = $this->isMethod('post');
        $time = 'date_format:'.BranchMembershipService::LOCAL_FORMAT;

        return [
            'user_id' => $granting ? ['required', 'integer'] : ['missing'],
            'starts_at' => $granting ? ['required', 'string', $time] : ['missing'],
            'ends_at' => ['nullable', 'string', $time],
            'is_primary' => ['required', 'boolean'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'status' => ['missing'],
            'created_at' => ['missing'],
        ];
    }
}
