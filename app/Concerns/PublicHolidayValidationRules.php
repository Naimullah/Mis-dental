<?php

namespace App\Concerns;

use App\Enums\PublicHolidayStatus;
use App\Support\SafeText;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

/** Table 093: one set of rules for the page request and the service. The status is only ever set by a named action. */
trait PublicHolidayValidationRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalizeHolidayInput(array $input): array
    {
        if (is_string($input['name'] ?? null)) {
            $input['name'] = SafeText::normalize($input['name']);
        }

        return $input;
    }

    /** @return array<string, mixed> */
    protected function holidayRules(bool $creating, mixed $countryCode): array
    {
        $country = is_string($countryCode) ? $countryCode : '';

        return [
            'country_code' => $creating
                ? ['bail', 'required', 'string', 'regex:/\A[A-Z]{2}\z/', Rule::exists('countries', 'iso2')]
                // The country never changes: an edit may repeat it but not move the holiday.
                : ['sometimes', Rule::in([$country])],
            'administrative_area_id' => ['bail', 'present', 'nullable', 'integer', Rule::exists('administrative_areas', 'id')->whereNull('deleted_at')
                ->where(fn (Builder $query) => $query->where('country_code', $country))],
            'holiday_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            // A new holiday is always a draft; an edit cannot touch the status.
            'status' => $creating ? ['sometimes', Rule::in([PublicHolidayStatus::Draft->value])] : ['missing'],
        ];
    }
}
