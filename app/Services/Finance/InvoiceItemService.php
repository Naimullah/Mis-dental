<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceItem;
use App\Models\Users\User;
use App\Policies\InvoiceItemPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Lines of one branch's invoices. Every operation is checked against this exact branch, and lines change only while the
 * invoice is a draft. A line is typed by hand or bills a performed or signed session procedure of the invoice's patient,
 * whose description, price and quantity are copied and cannot be typed. Tax and line total are computed, and the invoice
 * totals are rewritten from the lines in the same transaction. Audit rows carry ids and changed field names only.
 */
final class InvoiceItemService
{
    private const MAXIMUM = '99999999999.9999';

    public function __construct(
        private readonly InvoiceItemPolicy $policy,
        private readonly InvoiceCalculator $calculator,
        private readonly InvoiceItemToothService $teeth,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<InvoiceItem> */
    public function visible(User $actor, ClinicBranch $branch, int $invoiceId): Builder
    {
        $invoice = $this->invoice($this->authorize($actor, $branch, 'view'), $invoiceId);

        return InvoiceItem::query()->where('clinic_id', $invoice->clinic_id)->where('invoice_id', $invoice->getKey());
    }

    /**
     * Procedures that may still be billed on this draft.
     *
     * @return list<array{id: int, description: string, fee: string, performed_at: string}>
     */
    public function billableProcedures(User $actor, ClinicBranch $branch, int $invoiceId): array
    {
        $invoice = $this->invoice($this->authorize($actor, $branch, 'create'), $invoiceId);
        $minor = $this->minorUnits($invoice);

        return array_values($this->procedures($invoice)->orderByDesc('p.performed_at')->orderByDesc('p.id')->limit(100)->get()
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'description' => $this->description((string) $row->display_name),
                'fee' => (string) $this->calculator->stored($row->actual_fee, $minor), 'performed_at' => (string) $row->performed_at])->all());
    }

    /**
     * Tax codes that may be chosen for this draft: those of the legal entity's country in effect today.
     *
     * @return list<array{id: int, code: string, description: string, rate_percent: string}>
     */
    public function taxCodeOptions(User $actor, ClinicBranch $branch, int $invoiceId): array
    {
        $branch = $this->authorize($actor, $branch, 'view');
        $invoice = $this->invoice($branch, $invoiceId);

        return array_values($this->calculator->taxCodes($this->country($invoice), $this->today($branch))->orderBy('code')->get()
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'code' => (string) $row->code, 'description' => (string) $row->description,
                'rate_percent' => (string) $row->rate_percent])->all());
    }

    /** @param array<string, mixed> $data Input validated by InvoiceItemRequest. */
    public function create(User $actor, ClinicBranch $branch, int $invoiceId, array $data): InvoiceItem
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId, $data): InvoiceItem {
            $branch = $this->authorize($actor, $branch, 'create');
            $invoice = $this->draft($branch, $invoiceId);
            $this->requireNoLiveDiscount($invoice);
            $minor = $this->minorUnits($invoice);

            $procedureId = isset($data['procedure_id']) ? (int) $data['procedure_id'] : null;
            if ($procedureId !== null) {
                $procedure = $this->procedures($invoice)->where('p.id', $procedureId)->first();
                if ($procedure === null) {
                    throw ValidationException::withMessages(['procedure_id' => __('This procedure cannot be billed on this invoice.')]);
                }
                $data = [
                    'description_snapshot' => $this->description((string) $procedure->display_name), 'quantity' => '1',
                    'unit_price_snapshot' => (string) $this->calculator->stored($procedure->actual_fee, $minor),
                ] + $data;
            }

            $now = $this->now();
            $line = new InvoiceItem;
            $line->forceFill([
                'clinic_id' => $invoice->clinic_id, 'invoice_id' => $invoice->getKey(), 'procedure_id' => $procedureId,
                'created_by' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ] + $this->values($branch, $invoice, $data, $minor));
            $this->save($line);
            if (isset($data['tooth_ids'])) {
                $this->teeth->sync($actor, $branch, $line, $this->toothIds($data['tooth_ids']));
            }
            $this->recalculate($invoice, $minor);
            $this->record($actor, $line, 'created', ['procedure_id' => [null, $procedureId === null ? null : (string) $procedureId]]);

            return $line;
        }, 3);
    }

    /** @param array<string, mixed> $data Input validated by InvoiceItemRequest. A procedure line takes discount and tax only. */
    public function update(User $actor, ClinicBranch $branch, int $invoiceId, int $itemId, array $data): InvoiceItem
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId, $itemId, $data): InvoiceItem {
            $branch = $this->authorize($actor, $branch, 'update');
            $invoice = $this->draft($branch, $invoiceId);
            $this->requireNoLiveDiscount($invoice);
            $minor = $this->minorUnits($invoice);
            $line = $this->line($invoice, $itemId);

            $data += ['tax_code_id' => $line->tax_code_id, 'line_discount_snapshot' => (string) $this->calculator->stored($line->line_discount_snapshot, $minor)];

            if ($line->procedure_id !== null) {
                if (array_intersect_key($data, array_flip(['description_snapshot', 'quantity', 'unit_price_snapshot'])) !== []) {
                    throw ValidationException::withMessages(['procedure_id' => __('A billed procedure keeps its description, quantity and price.')]);
                }
                $data = ['description_snapshot' => $line->description_snapshot, 'quantity' => $line->quantity,
                    'unit_price_snapshot' => (string) $this->calculator->stored($line->unit_price_snapshot, $minor)] + $data;
            } elseif (! isset($data['description_snapshot'], $data['quantity'], $data['unit_price_snapshot'])) {
                throw ValidationException::withMessages(['description_snapshot' => __('Enter the description, quantity and price.')]);
            }

            $values = $this->values($branch, $invoice, $data, $minor);
            $changes = [];
            foreach ($values as $field => $value) {
                $old = $line->getAttribute($field);
                $same = in_array($field, ['description_snapshot', 'tax_code_id'], true) || $old === null || $value === null
                    ? $old === $value
                    : BigDecimal::of((string) $old)->isEqualTo(BigDecimal::of((string) $value));
                if (! $same) {
                    $changes[$field] = [null, 'changed'];
                }
            }
            if (isset($data['tooth_ids'])) {
                $this->teeth->sync($actor, $branch, $line, $this->toothIds($data['tooth_ids']));
            }
            if ($changes === []) {
                return $line;
            }
            $line->forceFill($values + ['updated_at' => $this->now()]);
            $this->save($line);
            $this->recalculate($invoice, $minor);
            $this->record($actor, $line, 'updated', $changes);

            return $line;
        }, 3);
    }

    /** Removes a line from a draft. A billed procedure becomes billable again. */
    public function remove(User $actor, ClinicBranch $branch, int $invoiceId, int $itemId): void
    {
        DB::transaction(function () use ($actor, $branch, $invoiceId, $itemId): void {
            $branch = $this->authorize($actor, $branch, 'update');
            $invoice = $this->draft($branch, $invoiceId);
            $this->requireNoLiveDiscount($invoice);
            $line = $this->line($invoice, $itemId);
            $this->teeth->removeAll($actor, $line);
            if (! $line->delete()) {
                throw new RuntimeException('Invoice line removal failed.');
            }
            $this->recalculate($invoice, $this->minorUnits($invoice));
            $this->record($actor, $line, 'removed', ['procedure_id' => [$line->procedure_id === null ? null : (string) $line->procedure_id, null]]);
        }, 3);
    }

    /**
     * Replaces the teeth of a manual line of a draft. Needs the line teeth permissions only: the line itself is unchanged.
     *
     * @param  list<int>  $toothIds
     */
    public function setTeeth(User $actor, ClinicBranch $branch, int $invoiceId, int $itemId, array $toothIds): void
    {
        DB::transaction(function () use ($actor, $branch, $invoiceId, $itemId, $toothIds): void {
            $branch = $this->authorize($actor, $branch, 'view');
            $invoice = $this->draft($branch, $invoiceId);
            $this->teeth->sync($actor, $branch, $this->line($invoice, $itemId), $this->toothIds($toothIds));
        }, 3);
    }

    /** @return list<int> */
    private function toothIds(mixed $value): array
    {
        return array_values(array_map(static fn ($id): int => (int) $id, (array) $value));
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
            throw ValidationException::withMessages(['invoice' => __('Lines can change only while the invoice is a draft.')]);
        }

        return $invoice;
    }

    /** Whether a requested or approved discount holds the lines as they are. */
    public function discountLocked(int $invoiceId): bool
    {
        return Schema::hasTable('discounts') && DB::table('discounts')->where('invoice_id', $invoiceId)
            ->whereIn('status', ['requested', 'approved'])->whereNull('deleted_at')->exists();
    }

    private function requireNoLiveDiscount(Invoice $invoice): void
    {
        if ($this->discountLocked((int) $invoice->getKey())) {
            throw ValidationException::withMessages(['invoice' => __('Reject, revoke or archive the invoice discount before changing lines.')]);
        }
    }

    private function line(Invoice $invoice, int $itemId): InvoiceItem
    {
        return InvoiceItem::query()->where('clinic_id', $invoice->clinic_id)->where('invoice_id', $invoice->getKey())->lockForUpdate()->findOrFail($itemId);
    }

    /** Performed or signed procedures of the invoice's patient, branch and currency that no live invoice carries. */
    private function procedures(Invoice $invoice): QueryBuilder
    {
        return DB::table('session_procedures as p')
            ->join('treatment_sessions as s', fn ($join) => $join->on('s.id', '=', 'p.session_id')->on('s.clinic_id', '=', 'p.clinic_id'))
            ->join('clinic_services as cs', fn ($join) => $join->on('cs.id', '=', 'p.clinic_service_id')->on('cs.clinic_id', '=', 'p.clinic_id'))
            ->where('p.clinic_id', $invoice->clinic_id)->whereIn('p.status', ['performed', 'signed'])
            ->where('s.patient_id', $invoice->patient_id)->where('s.branch_id', $invoice->branch_id)->where('p.currency_code', $invoice->currency_code)
            ->whereNotExists(fn (QueryBuilder $billed) => $billed->selectRaw('1')->from('invoice_items as l')
                ->join('invoices as i', 'i.id', '=', 'l.invoice_id')->whereColumn('l.procedure_id', 'p.id')->where('i.status', '!=', 'void'))
            ->select(['p.id', 'p.actual_fee', 'p.performed_at', 'cs.display_name']);
    }

    /**
     * The stored values of a line, computed from its description, quantity, price, discount and tax code.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(ClinicBranch $branch, Invoice $invoice, array $data, int $minor): array
    {
        $price = (string) $data['unit_price_snapshot'];
        $discount = (string) ($data['line_discount_snapshot'] ?? '0');
        foreach (['unit_price_snapshot' => $price, 'line_discount_snapshot' => $discount] as $field => $amount) {
            if (BigDecimal::of($amount)->strippedOfTrailingZeros()->getScale() > $minor) {
                throw ValidationException::withMessages([$field => __('This currency does not allow that many decimal places.')]);
            }
        }

        $taxCodeId = isset($data['tax_code_id']) ? (int) $data['tax_code_id'] : null;
        $rate = null;
        if ($taxCodeId !== null) {
            $rate = $this->calculator->taxCodes($this->country($invoice), $this->today($branch))->where('id', $taxCodeId)->value('rate_percent');
            if ($rate === null) {
                throw ValidationException::withMessages(['tax_code_id' => __('Select a tax code that applies today.')]);
            }
        }

        $amounts = $this->calculator->line((string) $data['quantity'], $price, $discount, $rate === null ? null : (string) $rate, $minor);
        if ($amounts['discount']->isGreaterThan($amounts['gross'])) {
            throw ValidationException::withMessages(['line_discount_snapshot' => __('The discount is larger than the line.')]);
        }
        $maximum = BigDecimal::of(self::MAXIMUM);
        if ($amounts['gross']->isGreaterThan($maximum) || $amounts['total']->isGreaterThan($maximum)) {
            throw ValidationException::withMessages(['unit_price_snapshot' => __('The amount is too large.')]);
        }

        return [
            'description_snapshot' => (string) $data['description_snapshot'], 'quantity' => (string) $data['quantity'],
            'unit_price_snapshot' => $price, 'line_discount_snapshot' => (string) $amounts['discount'], 'tax_code_id' => $taxCodeId,
            'tax_amount_snapshot' => (string) $amounts['tax'], 'line_total_snapshot' => (string) $amounts['total'],
        ];
    }

    private function recalculate(Invoice $invoice, int $minor): void
    {
        $totals = $this->calculator->totals((int) $invoice->getKey(), $minor);
        unset($totals['lines']);
        if (BigDecimal::of($totals['subtotal_snapshot'])->isGreaterThan(self::MAXIMUM) || BigDecimal::of($totals['grand_total_snapshot'])->isGreaterThan(self::MAXIMUM)) {
            throw ValidationException::withMessages(['unit_price_snapshot' => __('The amount is too large.')]);
        }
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

    private function save(InvoiceItem $line): void
    {
        try {
            if (! $line->save()) {
                throw new RuntimeException('Invoice line save failed.');
            }
        } catch (QueryException $error) {
            if (str_contains($error->getMessage(), 'already on an invoice')) {
                throw ValidationException::withMessages(['procedure_id' => __('This procedure cannot be billed on this invoice.')]);
            }
            // The original message carries the bound values, the description and amounts among them.
            throw new RuntimeException('Invoice line save failed.');
        }
    }

    private function minorUnits(Invoice $invoice): int
    {
        return (int) DB::table('currencies')->where('code', $invoice->currency_code)->value('minor_units');
    }

    private function country(Invoice $invoice): string
    {
        return (string) DB::table('clinic_legal_entities')->where('clinic_id', $invoice->clinic_id)->where('id', $invoice->legal_entity_id)->value('country_code');
    }

    private function today(ClinicBranch $branch): string
    {
        $zone = $branch->time_zone;

        return now()->setTimezone($zone !== null && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC')->format('Y-m-d');
    }

    private function description(string $name): string
    {
        return mb_substr(trim($name), 0, 255);
    }

    private function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Ids and field names, never amounts or text. */
    private function record(User $actor, InvoiceItem $line, string $event, array $changes): void
    {
        $eventId = $this->audit->record('invoice_item.'.$event, 'invoice_item', $line->getKey(), $actor, clinicId: (int) $line->clinic_id);
        $this->audit->recordChanges($eventId, ['invoice_id' => [null, (string) $line->invoice_id], ...$changes]);
    }
}
