<?php

namespace App\Http\Requests;

use App\Policies\LegalEntityTaxRegistrationPolicy;
use Illuminate\Foundation\Http\FormRequest;

class CloseLegalEntityTaxRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(LegalEntityTaxRegistrationPolicy::class)->abilities($this->user(), $this->route('clinic'))['update'];
    }

    public function rules(): array
    {
        return [
            'valid_until' => ['required', 'date_format:Y-m-d'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'legal_entity_id' => ['missing'],
            'tax_type' => ['missing'],
            'tax_number' => ['missing'],
            'tax_number_encrypted' => ['missing'],
            'valid_from' => ['missing'],
            'created_at' => ['missing'],
        ];
    }
}
