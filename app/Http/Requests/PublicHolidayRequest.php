<?php

namespace App\Http\Requests;

use App\Concerns\PublicHolidayValidationRules;
use App\Models\PublicHolidays\PublicHoliday;
use App\Policies\PublicHolidayPolicy;
use Illuminate\Foundation\Http\FormRequest;

class PublicHolidayRequest extends FormRequest
{
    use PublicHolidayValidationRules;

    public function authorize(): bool
    {
        return $this->user() !== null
            && app(PublicHolidayPolicy::class)->allows($this->user(), $this->route('holiday') instanceof PublicHoliday ? 'update' : 'create');
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeHolidayInput($this->only(['name'])));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $holiday = $this->route('holiday');

        return $this->holidayRules(! $holiday instanceof PublicHoliday, $holiday instanceof PublicHoliday ? $holiday->country_code : $this->input('country_code'));
    }
}
