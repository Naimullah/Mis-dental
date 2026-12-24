<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Table 111: the full list of services a dentist performs. Permission is checked by the route and the service. */
class SaveDentistCompetenciesRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'service_ids' => ['present', 'array', 'max:2000'],
            'service_ids.*' => ['integer', 'distinct'],
            'clinic_id' => ['missing'],
            'dentist_id' => ['missing'],
        ];
    }
}
