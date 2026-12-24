<?php

namespace App\Http\Requests;

class SaveBranchContactRequest extends SaveClinicContactRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...parent::rules(), 'branch_id' => ['missing'], 'id' => ['missing'], 'created_at' => ['missing']];
    }
}
