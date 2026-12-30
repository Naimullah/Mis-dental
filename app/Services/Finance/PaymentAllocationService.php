<?php

namespace App\Services\Finance;

use App\Enums\PatientCreditNoteStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\PatientCreditNote;
use App\Models\Finance\PatientRefund;
use App\Models\Finance\PaymentAllocation;
use App\Models\Users\User;
use App\Policies\PaymentAllocationPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PaymentAllocationService
{
    public function __construct(private PaymentAllocationPolicy $policy, private AuditTrail $audit) {}

    private function scope(ClinicBranch $branch): Builder
    {
        return PaymentAllocation::query()
            ->join('patient_payments as p', fn ($j) => $j->on('p.id', 'payment_allocations.payment_id')->on('p.clinic_id', 'payment_allocations.clinic_id'))
            ->join('invoices as i', fn ($j) => $j->on('i.id', 'payment_allocations.invoice_id')->on('i.clinic_id', 'payment_allocations.clinic_id'))
            ->where('payment_allocations.clinic_id', $branch->clinic_id)
            ->where('p.collected_at_branch_id', $branch->id)->where('i.branch_id', $branch->id);
    }

    public function listing(User $actor, ClinicBranch $branch, array $filters): array
    {
        $can = $this->policy->authorize($actor, $branch, 'view');
        $query = $this->scope($branch);
        if (($filters['q'] ?? '') !== '') {
            $like = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('p.receipt_no', 'like', $like)->orWhere('i.invoice_no', 'like', $like));
        }
        if ($filters['currency'] ?? null) {
            $query->where('payment_allocations.currency_code', strtoupper($filters['currency']));
        }
        $allocations = $query->orderBy('payment_allocations.'.($filters['sort'] ?? 'applied_at'), $filters['dir'] ?? 'desc')
            ->orderByDesc('payment_allocations.id')
            ->paginate(20, ['payment_allocations.*', 'p.receipt_no', 'i.invoice_no', 'i.status as invoice_status'])
            ->appends($filters);

        return compact('allocations', 'can');
    }

    public function choices(User $actor, ClinicBranch $branch, array $filters): array
    {
        $this->policy->authorize($actor, $branch, 'create');
        $payments = DB::table('patient_payments')->where('clinic_id', $branch->clinic_id)
            ->where('collected_at_branch_id', $branch->id)->where('status', 'posted')
            ->where('receipt_no', 'like', '%'.($filters['receipt'] ?? '').'%')
            ->orderByDesc('id')->limit(30)->get(['id', 'receipt_no', 'patient_id', 'currency_code', DB::raw('CAST(amount AS TEXT) as amount')]);
        $this->remaining($branch, $payments, 'payment_id');
        $payments = $payments->filter(fn ($row) => BigDecimal::of($row->remaining)->isPositive())->values();
        $selected = $payments->firstWhere('id', $filters['payment'] ?? null);
        $invoices = collect();
        if ($selected) {
            $invoices = DB::table('invoices')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
                ->where('patient_id', $selected->patient_id)->where('currency_code', $selected->currency_code)
                ->whereIn('status', ['issued', 'partly_paid'])->where('invoice_no', 'like', '%'.($filters['invoice'] ?? '').'%')
                ->orderByDesc('id')->limit(30)->get(['id', 'invoice_no', DB::raw('CAST(grand_total_snapshot AS TEXT) as amount')]);
            $this->remaining($branch, $invoices, 'invoice_id');
        }

        return [
            'payments' => $payments->map(fn ($payment) => [
                'id' => $payment->id, 'receipt_no' => $payment->receipt_no,
                'currency_code' => $payment->currency_code, 'remaining' => $payment->remaining,
            ]),
            'invoices' => $invoices,
        ];
    }

    private function remaining(ClinicBranch $branch, Collection $rows, string $key): void
    {
        $used = DB::table('payment_allocations')->where('clinic_id', $branch->clinic_id)->whereIn($key, $rows->pluck('id'))
            ->selectRaw("$key, CAST(applied_amount AS TEXT) AS amount")->get()->groupBy($key);
        foreach ($rows as $row) {
            $amount = BigDecimal::of($row->amount);
            // Money refunded, or reserved for a refund, is no longer free to allocate.
            if ($key === 'payment_id') {
                $amount = $amount->minus($this->refunded($branch->clinic_id, ['payment_id' => (int) $row->id, 'invoice_id' => null]));
            }
            foreach ($used->get($row->id, []) as $part) {
                $amount = $amount->minus($part->amount);
            }
            // A posted credit note takes its amount off what the patient still owes.
            if ($key === 'invoice_id') {
                $amount = $amount->minus($this->credited($branch->clinic_id, (int) $row->id));
                $amount = $amount->isNegative() ? BigDecimal::zero() : $amount;
            }
            $row->remaining = (string) $amount->toScale(4);
            unset($row->amount);
        }
    }

    public function apply(User $actor, ClinicBranch $branch, array $data, ?int $id = null): void
    {
        DB::transaction(function () use ($actor, $branch, $data, $id) {
            $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
            $action = $id === null ? 'create' : 'update';
            $this->policy->authorize($actor, $branch, $action);
            $clinic = $branch->clinic_id;

            // Links are immutable. Resolve them before locking, then reread the amount under both locks.
            $links = $id === null ? (object) $data : $this->scope($branch)->whereKey($id)
                ->firstOrFail(['payment_allocations.payment_id', 'payment_allocations.invoice_id']);
            $payment = DB::table('patient_payments')->where('clinic_id', $clinic)->where('collected_at_branch_id', $branch->id)
                ->where('id', $links->payment_id)->where('status', 'posted')->lockForUpdate()
                ->first(['id', 'patient_id', 'currency_code', DB::raw('CAST(amount AS TEXT) as amount')]);
            $invoice = $payment ? DB::table('invoices')->where('clinic_id', $clinic)->where('branch_id', $branch->id)
                ->where('id', $links->invoice_id)->where('patient_id', $payment->patient_id)->where('currency_code', $payment->currency_code)
                ->whereIn('status', $id === null ? ['issued', 'partly_paid'] : ['issued', 'partly_paid', 'paid'])
                ->lockForUpdate()->first(['id', 'status', DB::raw('CAST(grand_total_snapshot AS TEXT) as amount')]) : null;
            if (! $invoice) {
                throw ValidationException::withMessages(['invoice_id' => __('Choose a matching receipt and invoice.')]);
            }

            $existing = PaymentAllocation::where('clinic_id', $clinic)->whereKey($id);
            $before = $id === null ? null : (clone $existing)->lockForUpdate()->firstOrFail()->applied_amount;
            $minor = DB::table('currencies')->where('code', $payment->currency_code)->value('minor_units');
            if ($minor === null || $minor < 0 || $minor > 4) {
                throw ValidationException::withMessages(['applied_amount' => __('Invalid payment or unavailable selection.')]);
            }
            $amount = BigDecimal::of($data['applied_amount'])->toScale($minor, RoundingMode::HalfUp)->toScale(4);
            if (! $amount->isPositive()) {
                throw ValidationException::withMessages(['applied_amount' => __('Enter a positive allocation amount.')]);
            }
            if ($id !== null && trim($data['reason'] ?? '') === '') {
                throw ValidationException::withMessages(['reason' => __('Enter a correction reason of up to 500 characters.')]);
            }
            $applied = $amount->plus($this->allocated($clinic, 'payment_id', $payment->id, $id))
                ->plus($this->refunded($clinic, ['payment_id' => (int) $payment->id, 'invoice_id' => null]));
            $paid = $amount->plus($this->allocated($clinic, 'invoice_id', $invoice->id, $id));
            $owed = BigDecimal::of($invoice->amount)->minus($this->credited($clinic, (int) $invoice->id));
            // A reduction is always allowed, also on an invoice credited after it was paid.
            $grows = $before === null || $amount->isGreaterThan($before);
            if ($applied->isGreaterThan($payment->amount) || ($grows && $paid->isGreaterThan($owed))) {
                throw ValidationException::withMessages(['applied_amount' => __('Amount exceeds the available payment or invoice balance.')]);
            }
            if ($before === (string) $amount) {
                return;
            }
            if (! $grows && $this->refunded($clinic, ['invoice_id' => (int) $invoice->id])->isPositive()) {
                throw ValidationException::withMessages(['applied_amount' => __('This invoice has a refund, so its allocations cannot be reduced.')]);
            }

            if ($id !== null && DB::getSchemaBuilder()->hasTable('doctor_commission_entries')
                && DB::table('doctor_commission_entries')->where(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'payment_allocation_id' => $id])
                    ->where('status', '<>', 'reversed')->exists()) {
                throw ValidationException::withMessages(['applied_amount' => __('Reverse the commission before correcting this allocation.')]);
            }

            $now = now()->utc();
            if ($id === null) {
                $allocationId = DB::table('payment_allocations')->insertGetId([
                    'clinic_id' => $clinic, 'payment_id' => $payment->id, 'invoice_id' => $invoice->id,
                    'currency_code' => $payment->currency_code, 'applied_at' => $now->toIso8601String(),
                    'applied_amount' => (string) $amount,
                ]);
            } else {
                $existing->update(['applied_amount' => (string) $amount]);
                $allocationId = $id;
            }
            $status = $paid->isGreaterThanOrEqualTo($owed) ? 'paid' : 'partly_paid';
            if ($invoice->status !== $status) {
                DB::table('invoices')->where('clinic_id', $clinic)->where('id', $invoice->id)->update(['status' => $status, 'updated_at' => $now]);
                DB::table('invoice_events')->insert(['clinic_id' => $clinic, 'invoice_id' => $invoice->id, 'actor_id' => $actor->id,
                    'occurred_at' => $now, 'from_status' => $invoice->status, 'to_status' => $status]);
            }
            $event = $this->audit->record('payment_allocation.'.$action, 'payment_allocation', $allocationId, $actor, clinicId: $clinic);
            $this->audit->recordChanges($event, [
                'payment_id' => [null, (string) $payment->id], 'invoice_id' => [null, (string) $invoice->id],
                'applied_amount' => [$before, (string) $amount], 'invoice_status' => [$invoice->status, $status],
                'correction_reason' => [null, $id === null ? null : $data['reason']],
            ]);
        }, 3);
    }

    private function credited(int $clinic, int $invoice): BigDecimal
    {
        // Like the commission table below, credit notes may be absent from a partial schema.
        return DB::getSchemaBuilder()->hasTable('patient_credit_notes')
            ? PatientCreditNote::total($clinic, $invoice, [PatientCreditNoteStatus::Posted]) : BigDecimal::zero();
    }

    /** @param array<string, int|null> $where */
    private function refunded(int $clinic, array $where): BigDecimal
    {
        return DB::getSchemaBuilder()->hasTable('patient_refunds') ? PatientRefund::live($clinic, $where) : BigDecimal::zero();
    }

    // Both parent locks must already be held. Avoid SQLite SUM on binary floating-point money.
    private function allocated(int $clinic, string $key, int $parent, ?int $except): BigDecimal
    {
        $parts = DB::table('payment_allocations')->where('clinic_id', $clinic)->where($key, $parent)
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))
            ->selectRaw('CAST(applied_amount AS TEXT) AS amount')->cursor();
        $total = BigDecimal::zero();
        foreach ($parts as $part) {
            $total = $total->plus($part->amount);
        }

        return $total;
    }
}
