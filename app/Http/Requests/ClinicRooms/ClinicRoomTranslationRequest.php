<?php

namespace App\Http\Requests\ClinicRooms;

use App\Policies\ClinicRoomTranslationPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class ClinicRoomTranslationRequest extends FormRequest
{
    public function action(): string
    {
        return (string) str($this->route()->getName())->afterLast('.');
    }

    public function authorize(ClinicRoomTranslationPolicy $policy): bool
    {
        $policy->authorize($this->user(), $this->route('branch'), $this->action());

        return true;
    }

    public function rules(): array
    {
        return [
            'clinic_id' => ['missing'], 'room_id' => ['missing'], 'branch_id' => ['missing'], 'deleted_at' => ['missing'],
            'locale_code' => ['required', 'string', 'max:20'],
            'display_name' => in_array($this->action(), ['create', 'update'], true)
                ? ['required', 'string', 'max:160', 'regex:/\A[^\x00-\x1F\x7F]*\S[^\x00-\x1F\x7F]*\z/u'] : ['missing'],
        ];
    }
}
