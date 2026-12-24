<?php

namespace App\Services\PublicHolidays;

use App\Concerns\PublicHolidayValidationRules;
use App\Enums\PublicHolidayStatus;
use App\Models\PublicHolidays\PublicHoliday;
use App\Services\Audit\MasterDataAudit;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Table 093 lifecycle: create (always a draft), edit a draft or confirmed holiday, and the named state actions
 * confirm, cancel and reopen. No delete. Every change and its audit record share one transaction; a refused move is
 * recorded as a failure outside it.
 */
class PublicHolidayService
{
    use PublicHolidayValidationRules;

    /** @param array<string, mixed> $input */
    public function create(array $input): PublicHoliday
    {
        $input = $this->normalizeHolidayInput($input);
        $attributes = Validator::make($input, $this->holidayRules(true, $input['country_code'] ?? null))->validate();

        return $this->write('name', function () use ($attributes): PublicHoliday {
            $holiday = new PublicHoliday([...$attributes, 'status' => PublicHolidayStatus::Draft]);
            app(MasterDataAudit::class)->save($holiday, 'public_holiday');

            return $holiday;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): PublicHoliday
    {
        $holiday = PublicHoliday::query()->findOrFail($id);
        $input = $this->normalizeHolidayInput($input);
        $attributes = Validator::make($input, $this->holidayRules(false, $holiday->country_code))->validate();

        return $this->write('name', function () use ($id, $attributes): PublicHoliday {
            $holiday = PublicHoliday::query()->lockForUpdate()->findOrFail($id);
            if ($holiday->status === PublicHolidayStatus::Cancelled) {
                $this->refuse($id, 'status', __('This holiday is cancelled. Reopen it before editing.'));
            }

            unset($attributes['country_code']);
            $this->save($holiday->fill($attributes), null);

            return $holiday;
        });
    }

    public function confirm(int $id): PublicHoliday
    {
        return $this->move($id, PublicHolidayStatus::Confirmed, 'confirm', 'confirmed');
    }

    public function cancel(int $id): PublicHoliday
    {
        return $this->move($id, PublicHolidayStatus::Cancelled, 'cancel', 'cancelled');
    }

    public function reopen(int $id): PublicHoliday
    {
        return $this->move($id, PublicHolidayStatus::Draft, 'reopen', 'reopened');
    }

    private function move(int $id, PublicHolidayStatus $to, string $action, string $event): PublicHoliday
    {
        // A reopened holiday can collide with a newer live one for the same day.
        return $this->write('status', function () use ($id, $to, $action, $event): PublicHoliday {
            $holiday = PublicHoliday::query()->lockForUpdate()->findOrFail($id);
            if ($holiday->status->actionTo($to) !== $action) {
                $this->refuse($id, 'status', __('A :from holiday cannot become :to.', ['from' => $holiday->status->label(), 'to' => $to->label()]));
            }

            $holiday->status = $to;
            $this->save($holiday, $event);

            return $holiday;
        });
    }

    /** Field names only, plus the before and after of the status; names and dates are never copied into the audit. */
    private function save(PublicHoliday $holiday, ?string $event): void
    {
        $changes = [];
        foreach (array_keys($holiday->getDirty()) as $field) {
            $changes[$field] = $field === 'status'
                ? [(string) $holiday->getRawOriginal('status'), $holiday->status->value]
                : [null, 'changed'];
        }

        app(MasterDataAudit::class)->save($holiday, 'public_holiday', $event, $changes === [] ? null : $changes);
    }

    /** @return never */
    private function refuse(int $id, string $field, string $message): void
    {
        throw new RefusedHolidayWrite($id, $field, $message);
    }

    /**
     * @param  Closure(): PublicHoliday  $operation
     */
    private function write(string $duplicateField, Closure $operation): PublicHoliday
    {
        try {
            return DB::transaction($operation);
        } catch (RefusedHolidayWrite $refused) {
            app(MasterDataAudit::class)->refused('public_holiday', $refused->id);

            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains((string) $exception->getPrevious()?->getMessage(), 'public_holidays_live_unique')) {
                throw ValidationException::withMessages([$duplicateField => __('A holiday with this name already exists on this date for the same area.')]);
            }

            throw $exception;
        }
    }
}
