<?php

namespace App\Http\Requests\Patients;

use App\Models\PatientBranchAccess;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StorePatientBranchAccessRequest extends PatientBranchAccessRequest
{
    private ?CarbonImmutable $expiry = null;

    protected function prepareForValidation(): void
    {
        $value = $this->input('expires_at');
        if (! is_string($value) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/', $value)) {
            return;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        if ($date !== false && DateTimeImmutable::getLastErrors() === false) {
            $this->expiry = CarbonImmutable::instance($date)->utc();
            $this->merge(['expires_at' => $this->expiry->toDateTimeString()]);
        }
    }

    public function rules(): array
    {
        return [
            'patient_id' => ['bail', 'required', 'integer', 'min:1', Rule::exists('patients', 'id')->where('clinic_id', $this->clinicId())],
            'branch_id' => ['bail', 'required', 'integer', 'min:1', Rule::exists('clinic_branches', 'id')->where('clinic_id', $this->clinicId())],
            'grant_basis' => ['bail', 'required', 'string', 'max:40', Rule::in(array_keys(PatientBranchAccess::PURPOSES_BY_BASIS))],
            'purpose' => ['bail', 'required', 'string', 'max:40', Rule::in(['registration', 'care', 'follow_up', 'referral'])],
            'expires_at' => ['bail', 'nullable', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($this->expiry === null) {
                    $fail(__('Enter a valid grant expiry with a UTC offset and seconds.'));
                }
            }],
        ];
    }

    protected function validateOperation(Validator $validator): void
    {
        $values = $validator->getData();
        $registration = $values['grant_basis'] === 'registration';
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        if (! in_array($values['purpose'], PatientBranchAccess::PURPOSES_BY_BASIS[$values['grant_basis']], true)) {
            $validator->errors()->add('purpose', __('This purpose is not allowed for the selected grant basis.'));
        }
        if (! $registration && $this->expiry === null) {
            $validator->errors()->add('expires_at', __('An expiry is required for this grant basis.'));
        } elseif ($this->expiry !== null && ($this->expiry <= $now || (! $registration && $this->expiry > $now->addDays(30)))) {
            $validator->errors()->add('expires_at', $registration
                ? __('Grant expiry must be in the future.')
                : __('Grant expiry must be in the future and within 30 days.'));
        }
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        // Advisory only. The eventual service must reconcile elapsed grants atomically;
        // the partial unique index is the final guard under concurrent requests.
        $duplicate = PatientBranchAccess::query()->where([
            'clinic_id' => $this->clinicId(),
            'patient_id' => $values['patient_id'],
            'branch_id' => $values['branch_id'],
            'grant_status' => 'active',
        ])->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now->toDateTimeString()))->exists();

        if ($duplicate) {
            $validator->errors()->add('branch_id', __('An active grant already exists for this patient and branch.'));
        }
    }
}
