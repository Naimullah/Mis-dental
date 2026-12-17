<?php

namespace App\Http\Requests\Patients;

use App\Models\Patients\PatientConsent;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PatientConsentRequest extends FormRequest
{
    public function operation(): string
    {
        return match ($this->route()?->getName()) {
            'portal.patient-consents.store' => 'create',
            'portal.patient-consents.update' => 'edit',
            'portal.patient-consents.give' => 'give',
            'portal.patient-consents.withdraw' => 'withdraw',
            'portal.patient-consents.void' => 'void',
            default => abort(404),
        };
    }

    public static function ability(string $operation): string
    {
        return match ($operation) {
            'create' => 'create',
            'edit', 'give', 'withdraw' => 'update',
            'void' => 'voidConsent',
            default => abort(403),
        };
    }

    public function authorize(): bool
    {
        return $this->user()?->can(self::ability($this->operation()), [
            PatientConsent::class, (int) $this->route('clinic'), (int) $this->route('patient'),
        ]) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::normalize($this->only(['signer_name', 'signer_relationship'])));
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function normalize(array $data): array
    {
        foreach (['signer_name', 'signer_relationship'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = SafeText::normalize($data[$field]);
            }
        }

        return $data;
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'signer_name.*' => __('Enter a valid signer name.'),
            'signer_relationship.*' => __('Enter the relationship to the patient.'),
            'template_version_id.*' => __('Select a consent version.'),
            'accepted.*' => __('Confirm that you agree before signing.'),
            'reason.*' => __('Select a reason.'),
        ];
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        return self::constraints($this->operation());
    }

    /** @return array<string,list<mixed>> */
    public static function constraints(string $operation): array
    {
        $draft = in_array($operation, ['create', 'edit'], true);

        return [
            ...array_fill_keys(['id', 'clinic_id', 'patient_id', 'captured_by', 'given_at', 'withdrawn_at',
                'evidence_storage_key', 'consent_status', 'lawful_basis', 'locale_code'], ['missing']),
            'template_version_id' => $operation === 'create' ? ['required', 'integer', 'min:1'] : ['missing'],
            'signer_name' => $draft ? ['bail', 'required', 'string', 'max:180', SafeText::rule()] : ['missing'],
            'signer_relationship' => $draft ? ['bail', 'required', 'string', 'max:40', SafeText::rule()] : ['missing'],
            'is_guardian' => $draft ? ['required', 'boolean'] : ['missing'],
            'accepted' => $operation === 'give' ? ['required', 'accepted'] : ['missing'],
            'confirmation' => $operation === 'give' ? ['required', 'string', 'size:64'] : ['missing'],
            'reason' => $operation === 'void' ? ['required', Rule::in(['duplicate', 'entered_in_error'])] : ['missing'],
        ];
    }
}
