<?php

namespace App\Services\Finance;

use App\Enums\DoctorCommissionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\DoctorCommissionEntry;
use App\Models\Users\User;
use App\Policies\DoctorCommissionEntryPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class DoctorCommissionService
{
    public function __construct(
        private DoctorCommissionEntryPolicy $policy,
        private CommissionSources $sources,
        private CommissionCalculator $calculator,
        private AuditTrail $audit,
    ) {}

    /** @return Builder<DoctorCommissionEntry> */
    private function scoped(ClinicBranch $branch): Builder
    {
        return DoctorCommissionEntry::query()->where('doctor_commission_entries.clinic_id', $branch->clinic_id)
            ->where('doctor_commission_entries.branch_id', $branch->id);
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function listing(User $actor, ClinicBranch $branch, array $filters): array
    {
        $can = $this->policy->authorize($actor, $branch, 'view');
        $search = trim($filters['q'] ?? '');
        $entries = $this->scoped($branch)
            ->join('dentists as d', fn ($j) => $j->on('d.clinic_id', 'doctor_commission_entries.clinic_id')->on('d.id', 'doctor_commission_entries.dentist_id'))
            ->join('employees as e', fn ($j) => $j->on('e.clinic_id', 'd.clinic_id')->on('e.id', 'd.employee_id'))
            ->join('payment_allocations as a', fn ($j) => $j->on('a.clinic_id', 'd.clinic_id')->on('a.id', 'doctor_commission_entries.payment_allocation_id'))
            ->join('invoices as i', fn ($j) => $j->on('i.clinic_id', 'a.clinic_id')->on('i.id', 'a.invoice_id'))
            ->join('patient_payments as p', fn ($j) => $j->on('p.clinic_id', 'a.clinic_id')->on('p.id', 'a.payment_id'))
            ->where('i.branch_id', $branch->id)->where('p.collected_at_branch_id', $branch->id)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('e.first_name', 'like', "%$search%")
                ->orWhere('e.last_name', 'like', "%$search%")->orWhere('i.invoice_no', 'like', "%$search%")->orWhere('p.receipt_no', 'like', "%$search%")))
            ->when($filters['status'] ?? null, fn ($q, $state) => $q->where('doctor_commission_entries.status', $state))
            ->orderBy('doctor_commission_entries.'.($filters['sort'] ?? 'accrued_on'), $filters['dir'] ?? 'desc')
            ->orderByDesc('doctor_commission_entries.id')
            ->paginate(20, ['doctor_commission_entries.*', 'e.first_name', 'e.last_name', 'p.receipt_no', 'i.invoice_no'])->appends($filters);
        $choices = $can['create'] ? $this->sources->choices($branch, trim($filters['source'] ?? '')) : ['allocations' => [], 'contracts' => []];

        return compact('can', 'entries') + $choices;
    }

    public function accrue(User $actor, ClinicBranch $branch, int $allocationId, int $contractId, ?int $replaces = null): void
    {
        DB::transaction(function () use ($actor, $branch, $allocationId, $contractId, $replaces): void {
            $branch = $this->branch($actor, $branch, 'create');
            $clinic = $branch->clinic_id;
            $allocation = $this->sources->allocations($branch)->where('a.id', $allocationId)->lockForUpdate()
                ->first(['a.applied_at', 'a.currency_code', 'a.invoice_id', 'i.patient_id', DB::raw('CAST(a.applied_amount AS TEXT) AS amount'),
                    DB::raw('CAST(i.grand_total_snapshot AS TEXT) AS total'), DB::raw('CAST(i.tax_total_snapshot AS TEXT) AS tax')]);
            if (! $allocation) {
                $this->reject();
            }
            // The allocation lock serializes accrual and correction. A stale retry must never revive a reversal.
            $last = $this->scoped($branch)->where('payment_allocation_id', $allocationId)->orderByDesc('id')->lockForUpdate()->first();
            if ($last && $last->status !== DoctorCommissionStatus::Reversed) {
                if ($last->contract_id === $contractId) {
                    return;
                }
                $this->reject();
            }
            if ($last?->id !== $replaces) {
                $this->reject();
            }

            $date = Carbon::parse($allocation->applied_at, 'UTC')->setTimezone($branch->time_zone ?: 'UTC')->toDateString();
            $this->openPeriod($branch, $date);
            $effective = $this->sources->contracts($branch)->where('c.currency_code', $allocation->currency_code)->where('c.signed_on', '<=', $date)
                ->where('c.effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('c.effective_to')->orWhere('c.effective_to', '>=', $date))
                ->lockForUpdate();
            $contract = (clone $effective)->where('c.id', $contractId)->first(['c.dentist_id', 'c.commission_basis', DB::raw('CAST(c.commission_percent AS TEXT) AS rate')]);
            if (! $contract || (clone $effective)->where('c.dentist_id', $contract->dentist_id)->where('c.id', '<>', $contractId)->first()
                || ! DB::table('dentist_branch_assignments')->where(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'dentist_id' => $contract->dentist_id])
                ->whereIn('status', ['active', 'ended'])->where('starts_on', '<=', $date)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->lockForUpdate()->first()) {
                $this->reject();
            }
            $lines = DB::table('invoice_items')->where(['clinic_id' => $clinic, 'invoice_id' => $allocation->invoice_id])->pluck('procedure_id');
            $procedure = $lines->first();
            if ($lines->count() > 1) {
                throw ValidationException::withMessages(['commission' => __('This invoice requires an approved commission split.')]);
            }
            if ($procedure === null) {
                throw ValidationException::withMessages(['commission' => __('Charge requires commission review.')]);
            }
            $fee = DB::table('session_procedures as sp')->join('treatment_sessions as s', fn ($j) => $j->on('s.id', 'sp.session_id')->on('s.clinic_id', 'sp.clinic_id'))
                ->where(['sp.clinic_id' => $clinic, 'sp.id' => $procedure, 's.patient_id' => $allocation->patient_id, 's.branch_id' => $branch->id,
                    's.dentist_id' => $contract->dentist_id, 'sp.status' => 'signed', 'sp.currency_code' => $allocation->currency_code])
                ->lockForUpdate()->selectRaw('CAST(sp.actual_fee AS TEXT) AS fee')->first()?->fee;
            if ($fee === null) {
                $this->reject();
            }

            $minor = DB::table('currencies')->where('code', $allocation->currency_code)->value('minor_units');
            $amounts = $this->calculator->calculate($contract->commission_basis, $allocation->amount, $allocation->total,
                $allocation->tax, $fee, $contract->rate, $minor ?? -1);
            $row = ['clinic_id' => $clinic, 'branch_id' => $branch->id, 'dentist_id' => $contract->dentist_id, 'contract_id' => $contractId,
                'procedure_id' => $procedure, 'payment_allocation_id' => $allocationId, 'currency_code' => $allocation->currency_code,
                'accrued_on' => $date, 'status' => DoctorCommissionStatus::Accrued->value, ...$amounts];
            $id = DB::table('doctor_commission_entries')->insertGetId($row);
            $log = $this->audit->record('doctor_commission.accrue', 'doctor_commission_entry', $id, $actor, clinicId: $clinic);
            $changes = [];
            foreach ($row + ['commission_basis' => $contract->commission_basis, 'replaces_id' => $replaces] as $key => $value) {
                if ($value !== null) {
                    $changes[$key] = [null, (string) $value];
                }
            }
            $this->audit->recordChanges($log, $changes);
        }, 3);
    }

    public function transition(User $actor, ClinicBranch $branch, int $id, string $action, ?string $reason, ?string $evidence): void
    {
        DB::transaction(function () use ($actor, $branch, $id, $action, $reason, $evidence): void {
            $branch = $this->branch($actor, $branch, $action);
            $entry = $this->scoped($branch)->lockForUpdate()->findOrFail($id);
            $before = $entry->status;
            if ($action === 'reverse' && $before === DoctorCommissionStatus::Reversed) {
                return;
            }
            $next = $before->actions()[$action] ?? null;
            if (! $next) {
                throw ValidationException::withMessages(['commission' => __('This action is unavailable for the current commission status.')]);
            }
            $terms = DB::table('doctor_compensation_contracts')->where(['clinic_id' => $branch->clinic_id, 'id' => $entry->contract_id])->lockForUpdate()->firstOrFail();
            if ($action !== 'reverse' && (! $entry->procedure_id || ! $terms->approved_by || ! trim($terms->signed_reference ?? '')
                || ! $terms->signed_on || $terms->signed_on > $entry->accrued_on || $terms->effective_from > $entry->accrued_on
                || ($terms->effective_to && $terms->effective_to < $entry->accrued_on))) {
                throw ValidationException::withMessages(['commission' => __('Charge requires commission review.')]);
            }
            if ($terms->legal_entity_id !== $branch->legal_entity_id) {
                $this->reject();
            }
            $this->openPeriod($branch, $entry->accrued_on);
            if ($action === 'reverse' && trim($reason ?? '') === '') {
                throw ValidationException::withMessages(['reason' => __('Enter a reversal reason.')]);
            }
            if (($action === 'pay' || $before === DoctorCommissionStatus::Paid) && trim($evidence ?? '') === '') {
                throw ValidationException::withMessages(['evidence' => __('Provide a payment or recovery reference.')]);
            }
            if (Schema::hasTable('payroll_items') && app(PayrollCommissions::class)->held($branch->clinic_id, $id)) {
                throw ValidationException::withMessages(['commission' => __('This commission is on an unfinished payroll. Remove it there first.')]);
            }
            $this->scoped($branch)->whereKey($id)->update(['status' => $next->value]);
            $log = $this->audit->record('doctor_commission.'.$action, 'doctor_commission_entry', $id, $actor, clinicId: $branch->clinic_id);
            $this->audit->recordChanges($log, ['status' => [$before->value, $next->value],
                'reason' => [null, $reason], 'evidence' => [null, $evidence], 'branch_id' => [null, (string) $branch->id]]);
        }, 3);
    }

    private function branch(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $current = ClinicBranch::where('clinic_id', $branch->clinic_id)->lockForUpdate()->findOrFail($branch->id);
        $this->policy->authorize($actor, $current, $action);

        return $current;
    }

    private function openPeriod(ClinicBranch $branch, string $date): void
    {
        $today = now($branch->time_zone ?: 'UTC')->toDateString();
        if (Schema::hasTable('accounting_periods') && $branch->legal_entity_id && $date <= $today) {
            foreach (array_unique([$date, $today]) as $day) {
                $matches = DB::table('accounting_periods')->where(['clinic_id' => $branch->clinic_id, 'legal_entity_id' => $branch->legal_entity_id])
                    ->whereNull('deleted_at')->where('starts_on', '<=', $day)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $day))
                    ->lockForUpdate()->pluck('status');
                if ($matches->all() !== ['open']) {
                    throw ValidationException::withMessages(['commission' => __('An open accounting period is required.')]);
                }
            }

            return;
        }
        throw ValidationException::withMessages(['commission' => __('An open accounting period is required.')]);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['commission' => __('Choose a matching allocation, dentist and approved contract.')]);
    }
}
