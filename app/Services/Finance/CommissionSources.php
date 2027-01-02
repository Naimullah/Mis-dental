<?php

namespace App\Services\Finance;

use App\Models\Branches\ClinicBranch;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Shared branch restrictions for the selectors and the locked accrual checks. */
final class CommissionSources
{
    public function allocations(ClinicBranch $branch): Builder
    {
        return DB::table('payment_allocations as a')
            ->join('invoices as i', fn ($j) => $j->on('i.clinic_id', 'a.clinic_id')->on('i.id', 'a.invoice_id'))
            ->join('patient_payments as p', fn ($j) => $j->on('p.clinic_id', 'a.clinic_id')->on('p.id', 'a.payment_id'))
            ->where('a.clinic_id', $branch->clinic_id)->where('i.branch_id', $branch->id)
            ->where('p.collected_at_branch_id', $branch->id)->whereNotNull('i.legal_entity_id')
            ->where('i.legal_entity_id', $branch->legal_entity_id)->whereColumn('p.patient_id', 'i.patient_id')
            ->whereColumn('p.currency_code', 'a.currency_code')->whereColumn('i.currency_code', 'a.currency_code')
            ->where('p.status', 'posted')->whereIn('i.status', ['issued', 'partly_paid', 'paid']);
    }

    public function contracts(ClinicBranch $branch): Builder
    {
        return DB::table('doctor_compensation_contracts as c')
            ->join('dentists as d', fn ($j) => $j->on('d.clinic_id', 'c.clinic_id')->on('d.id', 'c.dentist_id'))
            ->join('employees as e', fn ($j) => $j->on('e.clinic_id', 'd.clinic_id')->on('e.id', 'd.employee_id'))
            ->where('c.clinic_id', $branch->clinic_id)->where('c.legal_entity_id', $branch->legal_entity_id)
            ->whereNotNull('c.approved_by')->whereNotNull('c.signed_on')->whereRaw('length(trim(c.signed_reference)) > 0')
            ->where('c.status', 'approved')->whereIn('c.compensation_type', ['commission', 'mixed'])
            ->whereExists(fn ($q) => $q->from('dentist_branch_assignments as da')
                ->whereColumn('da.clinic_id', 'c.clinic_id')->whereColumn('da.dentist_id', 'c.dentist_id')
                ->where('da.branch_id', $branch->id)->whereIn('da.status', ['active', 'ended'])
                ->whereColumn('da.starts_on', '<=', DB::raw("COALESCE(c.effective_to, '9999-12-31')"))
                ->where(fn ($q) => $q->whereNull('da.ends_on')->orWhereColumn('da.ends_on', '>=', 'c.effective_from')));
    }

    /** @return array<string,mixed> */
    public function choices(ClinicBranch $branch, string $search): array
    {
        $allocations = $this->allocations($branch)
            ->whereNotExists(fn ($q) => $q->from('doctor_commission_entries as live')
                ->whereColumn('live.clinic_id', 'a.clinic_id')->whereColumn('live.payment_allocation_id', 'a.id')
                ->where('live.status', '<>', 'reversed'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('i.invoice_no', 'like', "%$search%")->orWhere('p.receipt_no', 'like', "%$search%")))
            ->select(['a.id', 'a.currency_code', 'p.receipt_no', 'i.invoice_no', 'a.applied_at', 'i.id as invoice_id', 'i.patient_id'])
            ->selectRaw('CAST(a.applied_amount AS TEXT) AS amount')
            ->selectSub(fn ($q) => $q->from('doctor_commission_entries as old_entry')
                ->whereColumn('old_entry.clinic_id', 'a.clinic_id')->whereColumn('old_entry.payment_allocation_id', 'a.id')
                ->where('old_entry.branch_id', $branch->id)->selectRaw('MAX(old_entry.id)'), 'replaces_id')
            ->orderByDesc('a.id')->limit(50)->get();
        $contracts = $this->contracts($branch)->orderBy('e.last_name')->orderBy('c.id')
            ->select(['c.id', 'c.dentist_id', 'c.signed_on', 'e.first_name', 'e.last_name', 'c.commission_basis', 'c.currency_code', 'c.effective_from', 'c.effective_to'])
            ->selectRaw('CAST(c.commission_percent AS TEXT) AS rate')->get();

        // A single signed procedure is the only supported attribution. Keep ambiguous
        // charges visible for review without leaking patient IDs or document references.
        $lines = DB::table('invoice_items as l')
            ->leftJoin('session_procedures as sp', fn ($j) => $j->on('sp.clinic_id', 'l.clinic_id')->on('sp.id', 'l.procedure_id'))
            ->leftJoin('treatment_sessions as s', fn ($j) => $j->on('s.clinic_id', 'l.clinic_id')->on('s.id', 'sp.session_id')->where('s.branch_id', $branch->id))
            ->where('l.clinic_id', $branch->clinic_id)->whereIn('l.invoice_id', $allocations->pluck('invoice_id'))
            ->get(['l.invoice_id', 'sp.status', 'sp.currency_code', 's.dentist_id', 's.patient_id'])->groupBy('invoice_id');
        $assignments = DB::table('dentist_branch_assignments')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id])
            ->whereIn('status', ['active', 'ended'])->whereIn('dentist_id', $contracts->pluck('dentist_id'))
            ->get(['dentist_id', 'starts_on', 'ends_on'])->groupBy('dentist_id');
        foreach ($allocations as $a) {
            $day = Carbon::parse($a->applied_at, 'UTC')->setTimezone($branch->time_zone ?: 'UTC')->toDateString();
            $items = $lines->get($a->invoice_id, collect());
            $line = $items->count() === 1 ? $items->first() : null;
            $a->contract_id = null;
            if ($line?->status === 'signed' && $line->currency_code === $a->currency_code && $line->patient_id === $a->patient_id
                && $assignments->get($line->dentist_id, collect())->contains(fn ($d) => $d->starts_on <= $day && (! $d->ends_on || $d->ends_on >= $day))) {
                $matches = $contracts->filter(fn ($c) => $c->dentist_id === $line->dentist_id && $c->currency_code === $a->currency_code
                    && $c->signed_on <= $day && $c->effective_from <= $day && (! $c->effective_to || $c->effective_to >= $day));
                if ($matches->count() === 1) {
                    $a->contract_id = $matches->sole()->id;
                }
            }
            unset($a->applied_at, $a->invoice_id, $a->patient_id);
        }
        foreach ($contracts as $contract) {
            unset($contract->signed_on, $contract->dentist_id);
        }

        return compact('allocations', 'contracts');
    }
}
