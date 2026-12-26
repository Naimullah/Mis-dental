<?php

namespace App\Services\Finance;

use App\Enums\PayrollItemType;
use App\Enums\PayrollStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Payroll;
use App\Models\Finance\PayrollItem;
use App\Models\Users\User;
use App\Policies\PayrollItemPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Writes for payroll lines. Each change recalculates the draft payroll and makes the actor
 * its preparer. Audit records name the line and its reason, never an amount.
 */
final class PayrollItems
{
    public function __construct(
        private readonly PayrollItemPolicy $policy,
        private readonly PayrollAmounts $amounts,
        private readonly PayrollCommissions $commissions,
        private readonly AuditTrail $audit,
    ) {}

    public function create(User $actor, Clinic $clinic, int $payrollId, PayrollItemType $type, ?string $description,
        #[SensitiveParameter] ?string $amount, ?int $commissionEntryId): void
    {
        $this->write($actor, $clinic, $payrollId, 'create', 'create', function (Payroll $payroll, stdClass $period) use ($actor, $clinic, $type, $description, $amount, $commissionEntryId): void {
            $item = new PayrollItem;
            if ($type === PayrollItemType::Commission) {
                $entry = $this->commissions->eligible($clinic, $period, $payroll->employee_id, $payroll->currency_code)
                    ->where('e.id', $commissionEntryId)->first([DB::raw('CAST(e.earned_amount AS TEXT) as earned')]);
                if (! $entry || BigDecimal::of($entry->earned)->isLessThanOrEqualTo(0)) {
                    $this->fail('commission_entry_id', 'Choose an approved commission of this employee that is not on another payroll.');
                }
                $item->amount = $entry->earned;
                $item->commission_entry_id = $commissionEntryId;
            } else {
                $item->amount = $this->rounded($payroll->currency_code, $amount);
            }
            $item->forceFill(['clinic_id' => $clinic->id, 'payroll_id' => $payroll->id, 'item_type' => $type,
                'description' => $this->description($type, $description)]);
            $this->persist($item);
            $this->record($actor, $item, 'created', [
                'payroll_id' => [null, (string) $payroll->id], 'item_type' => [null, $type->value], 'description' => [null, $item->description],
                'commission_entry_id' => [null, $commissionEntryId === null ? null : (string) $commissionEntryId],
            ]);
        });
    }

    public function update(User $actor, Clinic $clinic, int $payrollId, int $id, PayrollItemType $type, ?string $description,
        #[SensitiveParameter] ?string $amount): void
    {
        $this->write($actor, $clinic, $payrollId, 'update', 'update', function (Payroll $payroll) use ($actor, $id, $type, $description, $amount): void {
            $item = $this->item($payroll, $id);
            $from = $item->item_type;
            $reason = $item->description;
            if (($from === PayrollItemType::Commission) !== ($type === PayrollItemType::Commission)) {
                $this->fail('item_type', 'A commission line cannot change type. Remove it and add a new line.');
            }
            // A commission keeps the earned amount; only its description can change.
            if ($from !== PayrollItemType::Commission) {
                $item->amount = $this->rounded($payroll->currency_code, $amount);
            }
            $item->forceFill(['item_type' => $type, 'description' => $this->description($type, $description)]);
            $this->persist($item);
            $this->record($actor, $item, 'updated', ['item_type' => [$from->value, $type->value], 'description' => [$reason, $item->description]]);
        });
    }

    public function remove(User $actor, Clinic $clinic, int $payrollId, int $id): void
    {
        $this->write($actor, $clinic, $payrollId, 'update', 'remove', function (Payroll $payroll) use ($actor, $id): void {
            $item = $this->item($payroll, $id);
            if (! $item->delete()) {
                throw new RuntimeException('The payroll line removal was cancelled.');
            }
            $this->record($actor, $item, 'removed', [
                'payroll_id' => [(string) $payroll->id, null], 'item_type' => [$item->item_type->value, null], 'description' => [$item->description, null],
                'commission_entry_id' => [$item->commission_entry_id === null ? null : (string) $item->commission_entry_id, null],
            ]);
        });
    }

    /**
     * Runs one locked change to the lines of a draft payroll, then recalculates the payroll.
     * The refusal of a finished payroll is audited after the transaction so that it is kept.
     *
     * @param  callable(Payroll, stdClass): void  $change
     */
    private function write(User $actor, Clinic $clinic, int $payrollId, string $ability, string $event, callable $change): void
    {
        $this->policy->authorize($actor, $clinic, $ability);
        try {
            $refused = DB::transaction(function () use ($actor, $clinic, $payrollId, $change): bool {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
                $payroll = Payroll::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($payrollId);
                if ($payroll->status !== PayrollStatus::Draft) {
                    return true;
                }
                $period = DB::table('payroll_periods')->where('clinic_id', $clinic->id)->where('id', $payroll->period_id)->lockForUpdate()->first();
                if (! $period || $period->status !== 'processing') {
                    $this->fail('payroll', 'Choose a payroll period of this clinic that is being processed.');
                }
                $change($payroll, $period);
                // Refuses a total deduction above the gross, which rolls the line change back.
                $payroll->forceFill($this->amounts->calculate($clinic, $period, $payroll->employee_id, $payroll->id) + ['prepared_by' => $actor->id]);
                if (! $payroll->save()) {
                    throw new RuntimeException('The payroll write was cancelled.');
                }

                return false;
            });
        } catch (QueryException) {
            // Database errors carry the bound amounts, so they are replaced before anything can log them.
            $this->fail('payroll', 'The payroll change could not be saved.');
        }
        if ($refused) {
            $this->audit->record('clinic.payroll_item_'.$event.'_refused', 'payroll', $payrollId, $actor, 'failure', clinicId: $clinic->id);
            $this->fail('payroll', 'Lines can change only while the payroll is a draft.');
        }
    }

    private function item(Payroll $payroll, int $id): PayrollItem
    {
        return PayrollItem::query()->where('clinic_id', $payroll->clinic_id)->where('payroll_id', $payroll->id)->lockForUpdate()->findOrFail($id);
    }

    private function rounded(string $currency, #[SensitiveParameter] ?string $amount): string
    {
        $minor = DB::table('currencies')->where('code', $currency)->value('minor_units');
        $scale = $minor === null ? -1 : (int) $minor;
        if ($scale < 0 || $scale > 4) {
            $this->fail('amount', 'The salary currency is not available.');
        }
        if ($amount === null || ! preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,4})?\z/', $amount)) {
            $this->fail('amount', 'Enter an amount greater than zero.');
        }
        $value = BigDecimal::of($amount)->toScale($scale, RoundingMode::HalfUp);
        if ($value->isLessThanOrEqualTo(0) || $value->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('amount', 'Enter an amount greater than zero.');
        }

        return (string) $value->toScale(4);
    }

    private function description(PayrollItemType $type, ?string $description): ?string
    {
        $description = trim($description ?? '');
        if ($type === PayrollItemType::Deduction && $description === '') {
            $this->fail('description', 'Enter the reason for the deduction.');
        }

        return $description === '' ? null : $description;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function persist(PayrollItem $item): void
    {
        if (! $item->save()) {
            throw new RuntimeException('The payroll line write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, PayrollItem $item, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.payroll_item_'.$event, 'payroll_item', $item->id, $actor, clinicId: $item->clinic_id);
        $this->audit->recordChanges($log, array_filter($changes, fn (array $change): bool => $change[0] !== null || $change[1] !== null));
    }
}
