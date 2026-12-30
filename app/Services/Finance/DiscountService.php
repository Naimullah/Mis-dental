<?php

namespace App\Services\Finance;

use App\Enums\DiscountStatus;
use App\Enums\DiscountType;
use App\Enums\InvoiceStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\Discount;
use App\Models\Finance\Invoice;
use App\Models\Users\User;
use App\Policies\DiscountPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Invoice-level discounts of one branch. Every operation is checked against this exact branch and works only on an
 * invoice of its clinic and branch, and writes happen only while that invoice is a draft. The amount is computed from
 * the lines after their own discounts; a taxed invoice takes no discount here. Approving and revoking rewrite the
 * invoice totals in the same transaction. Audit rows carry ids, type and states: never the reason or amounts.
 */
final class DiscountService
{
    public function __construct(
        private readonly DiscountPolicy $policy,
        private readonly InvoiceCalculator $calculator,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<Discount> The invoice's discounts, archived ones included. */
    public function visible(User $actor, ClinicBranch $branch, int $invoiceId): Builder
    {
        $invoice = $this->invoice($this->authorize($actor, $branch, 'view'), $invoiceId);

        return Discount::withTrashed()->where('clinic_id', $invoice->clinic_id)->where('invoice_id', $invoice->getKey());
    }

    /** @param array<string, mixed> $data Input validated by DiscountRequest. */
    public function create(User $actor, ClinicBranch $branch, int $invoiceId, array $data): Discount
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId, $data): Discount {
            $invoice = $this->draft($this->authorize($actor, $branch, 'create'), $invoiceId);
            $this->requireNoLive($invoice);
            $type = DiscountType::from((string) $data['discount_type']);
            $value = (string) $data['discount_value'];

            $now = $this->now();
            $discount = new Discount;
            $discount->forceFill([
                'clinic_id' => $invoice->clinic_id, 'invoice_id' => $invoice->getKey(), 'discount_type' => $type,
                'discount_value' => $value, 'applied_amount_snapshot' => $this->amount($invoice, $type, $value),
                'reason' => $data['reason'] ?? null, 'status' => DiscountStatus::Requested, 'requested_by' => $actor->getKey(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->save($discount);
            $this->record($actor, $discount, 'requested', ['status' => [null, DiscountStatus::Requested->value]]);

            return $discount;
        }, 3);
    }

    /** @param array<string, mixed> $data Input validated by DiscountRequest. Only a requested discount is edited. */
    public function update(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId, array $data): Discount
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId, $discountId, $data): Discount {
            $invoice = $this->draft($this->authorize($actor, $branch, 'update'), $invoiceId);
            $discount = $this->discount($invoice, $discountId);
            if ($discount->status !== DiscountStatus::Requested) {
                throw ValidationException::withMessages(['discount' => __('Only a requested discount can be edited.')]);
            }

            $type = DiscountType::from((string) $data['discount_type']);
            $value = (string) $data['discount_value'];
            $reason = $data['reason'] ?? null;
            $changes = [];
            if ($discount->discount_type !== $type) {
                $changes['discount_type'] = [$discount->discount_type->value, $type->value];
            }
            if (! BigDecimal::of($discount->discount_value)->isEqualTo(BigDecimal::of($value))) {
                $changes['discount_value'] = [null, 'changed'];
            }
            if ($discount->reason !== $reason) {
                $changes['reason'] = [null, 'changed'];
            }
            if ($changes === []) {
                return $discount;
            }

            $discount->forceFill(['discount_type' => $type, 'discount_value' => $value, 'reason' => $reason,
                'applied_amount_snapshot' => $this->amount($invoice, $type, $value), 'updated_at' => $this->now()]);
            $this->save($discount);
            $this->record($actor, $discount, 'updated', $changes);

            return $discount;
        }, 3);
    }

    public function approve(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId): void
    {
        DB::transaction(function () use ($actor, $branch, $invoiceId, $discountId): void {
            $invoice = $this->draft($this->authorize($actor, $branch, 'approve'), $invoiceId);
            $discount = $this->discount($invoice, $discountId);
            $from = $this->requireMove($discount, DiscountStatus::Approved);
            if ($discount->requested_by === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['discount' => __('You cannot approve your own discount request.')]);
            }

            $now = $this->now();
            $discount->forceFill(['status' => DiscountStatus::Approved, 'approved_by' => $actor->getKey(), 'approved_at' => $now, 'updated_at' => $now,
                'applied_amount_snapshot' => $this->amount($invoice, $discount->discount_type, $discount->discount_value)]);
            $this->save($discount);
            $this->recalculate($invoice);
            $this->record($actor, $discount, 'approved', ['status' => [$from->value, DiscountStatus::Approved->value]]);
        }, 3);
    }

    public function reject(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId): void
    {
        $this->decline($actor, $branch, $invoiceId, $discountId, DiscountStatus::Requested, 'rejected');
    }

    /** Takes an approval back while the invoice is still a draft. The audit keeps who had approved. */
    public function revoke(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId): void
    {
        $this->decline($actor, $branch, $invoiceId, $discountId, DiscountStatus::Approved, 'revoked');
    }

    public function archive(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId): void
    {
        DB::transaction(function () use ($actor, $branch, $invoiceId, $discountId): void {
            $invoice = $this->draft($this->authorize($actor, $branch, 'update'), $invoiceId);
            $discount = $this->discount($invoice, $discountId);
            if ($discount->status === DiscountStatus::Approved) {
                throw ValidationException::withMessages(['discount' => __('Revoke an approved discount before archiving it.')]);
            }
            $now = $this->now();
            $discount->forceFill(['deleted_at' => $now, 'updated_at' => $now]);
            $this->save($discount);
            $this->record($actor, $discount, 'archived', ['status' => [null, $discount->status->value]]);
        }, 3);
    }

    /** Refused while another discount is requested or approved. A requested one is checked against today's lines. */
    public function restore(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId): void
    {
        DB::transaction(function () use ($actor, $branch, $invoiceId, $discountId): void {
            $invoice = $this->draft($this->authorize($actor, $branch, 'update'), $invoiceId);
            $discount = Discount::onlyTrashed()->where('clinic_id', $invoice->clinic_id)->where('invoice_id', $invoice->getKey())
                ->lockForUpdate()->findOrFail($discountId);
            $this->requireNoLive($invoice);

            $values = ['deleted_at' => null, 'updated_at' => $this->now()];
            if ($discount->status === DiscountStatus::Requested) {
                $values['applied_amount_snapshot'] = $this->amount($invoice, $discount->discount_type, $discount->discount_value);
            }
            $discount->forceFill($values);
            $this->save($discount);
            $this->record($actor, $discount, 'restored', ['status' => [null, $discount->status->value]]);
        }, 3);
    }

    private function decline(User $actor, ClinicBranch $branch, int $invoiceId, int $discountId, DiscountStatus $expected, string $event): void
    {
        DB::transaction(function () use ($actor, $branch, $invoiceId, $discountId, $expected, $event): void {
            $invoice = $this->draft($this->authorize($actor, $branch, 'approve'), $invoiceId);
            $discount = $this->discount($invoice, $discountId);
            $from = $this->requireMove($discount, DiscountStatus::Rejected);
            if ($from !== $expected) {
                throw ValidationException::withMessages(['discount' => __('This discount cannot be changed that way.')]);
            }
            $discount->forceFill(['status' => DiscountStatus::Rejected, 'approved_by' => null, 'approved_at' => null, 'updated_at' => $this->now()]);
            $this->save($discount);
            if ($from === DiscountStatus::Approved) {
                $this->recalculate($invoice);
            }
            $this->record($actor, $discount, $event, ['status' => [$from->value, DiscountStatus::Rejected->value]]);
        }, 3);
    }

    private function requireMove(Discount $discount, DiscountStatus $to): DiscountStatus
    {
        if (! $discount->status->canMoveTo($to)) {
            throw ValidationException::withMessages(['discount' => __('This discount cannot be changed that way.')]);
        }

        return $discount->status;
    }

    private function requireNoLive(Invoice $invoice): void
    {
        if (Discount::query()->where('invoice_id', $invoice->getKey())->whereIn('status', [DiscountStatus::Requested->value, DiscountStatus::Approved->value])->exists()) {
            throw ValidationException::withMessages(['discount' => __('This invoice already has a requested or approved discount.')]);
        }
    }

    /** The amount the discount takes off the lines as they stand, rounded half up to the currency. */
    private function amount(Invoice $invoice, DiscountType $type, string $value): string
    {
        $minor = $this->minorUnits($invoice);
        $lines = DB::table('invoice_items')->where('invoice_id', $invoice->getKey())->get(['tax_code_id', 'tax_amount_snapshot', 'line_total_snapshot']);
        $base = BigDecimal::zero()->toScale($minor);
        foreach ($lines as $line) {
            if ($line->tax_code_id !== null) {
                throw ValidationException::withMessages(['discount' => __('An invoice with taxed lines takes no invoice discount. Use line discounts.')]);
            }
            $base = $base->plus($this->calculator->stored($line->line_total_snapshot, $minor)->minus($this->calculator->stored($line->tax_amount_snapshot, $minor)));
        }
        if (! $base->isPositive()) {
            throw ValidationException::withMessages(['discount' => __('Add priced lines before giving a discount.')]);
        }

        $given = BigDecimal::of($value);
        if ($type === DiscountType::Percentage) {
            if ($given->isGreaterThan(100)) {
                throw ValidationException::withMessages(['discount_value' => __('A percentage cannot be above 100.')]);
            }

            return (string) $base->multipliedBy($given)->dividedBy(100, $minor, RoundingMode::HalfUp);
        }
        if (! $given->toScale($minor, RoundingMode::HalfUp)->isEqualTo($given)) {
            throw ValidationException::withMessages(['discount_value' => __('The amount has more decimals than the currency allows.')]);
        }
        if ($given->isGreaterThan($base)) {
            throw ValidationException::withMessages(['discount_value' => __('The discount is larger than the invoice.')]);
        }

        return (string) $given->toScale($minor, RoundingMode::HalfUp);
    }

    private function recalculate(Invoice $invoice): void
    {
        $totals = $this->calculator->totals((int) $invoice->getKey(), $this->minorUnits($invoice));
        unset($totals['lines']);
        $invoice->forceFill($totals + ['updated_at' => $this->now()]);
        try {
            if (! $invoice->save()) {
                throw new RuntimeException('Invoice total save failed.');
            }
        } catch (QueryException) {
            // The original message carries the bound values.
            throw new RuntimeException('Invoice total save failed.');
        }
    }

    private function save(Discount $discount): void
    {
        try {
            if (! $discount->save()) {
                throw new RuntimeException('Discount save failed.');
            }
        } catch (QueryException) {
            // The original message carries the bound values, the reason among them.
            throw new RuntimeException('Discount save failed.');
        }
    }

    private function authorize(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        $this->policy->authorize($actor, $branch, $action);

        return $branch;
    }

    private function invoice(ClinicBranch $branch, int $invoiceId): Invoice
    {
        return Invoice::query()->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->lockForUpdate()->findOrFail($invoiceId);
    }

    private function draft(ClinicBranch $branch, int $invoiceId): Invoice
    {
        $invoice = $this->invoice($branch, $invoiceId);
        if ($invoice->status !== InvoiceStatus::Draft) {
            throw ValidationException::withMessages(['discount' => __('Discounts can change only while the invoice is a draft.')]);
        }

        return $invoice;
    }

    private function discount(Invoice $invoice, int $discountId): Discount
    {
        return Discount::query()->where('clinic_id', $invoice->clinic_id)->where('invoice_id', $invoice->getKey())->lockForUpdate()->findOrFail($discountId);
    }

    /** @return int<0, max> */
    private function minorUnits(Invoice $invoice): int
    {
        return max(0, (int) DB::table('currencies')->where('code', $invoice->currency_code)->value('minor_units'));
    }

    private function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, Discount $discount, string $event, array $changes): void
    {
        $eventId = $this->audit->record('discount.'.$event, 'discount', $discount->getKey(), $actor, clinicId: (int) $discount->clinic_id);
        $this->audit->recordChanges($eventId, ['invoice_id' => [null, (string) $discount->invoice_id],
            'discount_type' => [null, $discount->discount_type->value], ...$changes]);
    }
}
