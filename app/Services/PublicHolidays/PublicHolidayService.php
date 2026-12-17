<?php

namespace App\Services\PublicHolidays;

use App\Models\PublicHolidays\PublicHoliday;
use App\Services\Audit\MasterDataAudit;
use App\Support\SafeText;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PublicHolidayService
{
    /** @param array<string, mixed> $input */
    public function save(PublicHoliday $holiday, array $input): void
    {
        if (is_string($input['name'] ?? null)) {
            $input['name'] = SafeText::normalize($input['name']);
        }

        $country = $input['country_code'] ?? null;
        $attributes = Validator::make($input, [
            'country_code' => ['bail', 'required', 'string', 'regex:/\A[A-Z]{2}\z/', Rule::exists('countries', 'iso2')],
            'administrative_area_id' => ['bail', 'present', 'nullable', 'integer', Rule::exists('administrative_areas', 'id')
                ->where(fn (Builder $query) => $query->where('country_code', is_string($country) ? $country : ''))],
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'status' => $this->statusRules(),
        ])->validate();

        $this->write($holiday, $attributes);
    }

    public function updateStatus(PublicHoliday $holiday, mixed $status): void
    {
        $attributes = Validator::make(['status' => $status], ['status' => $this->statusRules()])->validate();
        $this->write($holiday, $attributes);
    }

    /** @param array<string, mixed> $attributes */
    private function write(PublicHoliday $holiday, array $attributes): void
    {
        DB::transaction(function () use ($holiday, $attributes): void {
            // Lock and compare against what is stored now, not what the request loaded.
            if ($holiday->exists) {
                $stored = PublicHoliday::query()->lockForUpdate()->findOrFail($holiday->id);
                $holiday->setRawAttributes($stored->getAttributes(), true);
            }

            app(MasterDataAudit::class)->save($holiday->fill($attributes), 'public_holiday');
        });
    }

    /** @return array<int, mixed> */
    private function statusRules(): array
    {
        return ['required', 'string', Rule::in(PublicHoliday::STATUSES)];
    }
}
