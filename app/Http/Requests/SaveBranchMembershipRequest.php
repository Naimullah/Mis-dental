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

    /** Field names as the signed-in user's language shows them on the form. */
    public function attributes(): array
    {
        return array_map(fn (string $label): string => mb_strtolower(__($label)), [
            'user_id' => 'User',
            'starts_at' => 'Starts at',
            'ends_at' => 'Ends at',
            'is_primary' => 'Primary branch',
        ]);
    }
}
