<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Table 110: the full list of a dentist's specialties. Permission is checked by the route and the service. */
class SaveDentistSpecialtiesRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'specialty_ids' => ['present', 'array', 'max:100'],
            'specialty_ids.*' => ['integer', 'distinct'],
            'clinic_id' => ['missing'],
            'dentist_id' => ['missing'],
        ];
    }
}
