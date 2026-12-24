<?php

namespace App\Http\Requests;

use App\Concerns\LegalEntityTaxRegistrationRules;
use App\Policies\LegalEntityTaxRegistrationPolicy;
use Illuminate\Foundation\Http\FormRequest;

class CreateLegalEntityTaxRegistrationRequest extends FormRequest
{
    use LegalEntityTaxRegistrationRules;

    public function authorize(): bool
    {
        return app(LegalEntityTaxRegistrationPolicy::class)->abilities($this->user(), $this->route('clinic'))['create'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeRegistration($this->only('tax_type')));
    }

    public function rules(): array
    {
        return $this->registrationRules();
    }
}
