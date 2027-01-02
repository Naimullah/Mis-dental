<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/** The link between payroll lines and table 131's commission entries. */
final class PayrollCommissions
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Approved entries of the employee that no live payroll holds.
     *
     * @param  stdClass  $period  a payroll_periods row of this clinic
     */
    public function eligible(Clinic $clinic, stdClass $period, int $employeeId, string $currency): Builder
    {
        return DB::table('doctor_commission_entries as e')
            ->join('dentists as d', fn ($join) => $join->on('d.clinic_id', '=', 'e.clinic_id')->on('d.id', '=', 'e.dentist_id'))
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'e.clinic_id')->on('b.id', '=', 'e.branch_id'))
            ->whereNotNull('e.procedure_id')->whereExists(fn ($q) => $this->contractEvidence($q))
            ->where('e.clinic_id', $clinic->id)->where('e.status', 'approved')->where('d.employee_id', $employeeId)
            ->where('e.currency_code', $currency)->where('b.legal_entity_id', $period->legal_entity_id)->where('e.accrued_on', '<=', $period->end_date)
            ->whereNotExists(fn ($query) => $query->from('payroll_items as i')
                ->join('payrolls as p', fn ($join) => $join->on('p.clinic_id', '=', 'i.clinic_id')->on('p.id', '=', 'i.payroll_id'))
                ->whereColumn('i.clinic_id', 'e.clinic_id')->whereColumn('i.commission_entry_id', 'e.id')->where('p.status', '<>', 'reversed'));
    }

    /** Whether the accounting periods allow every commission of this payroll to be marked paid. */
    public function payable(Clinic $clinic, int $payrollId): bool
    {
        foreach ($this->linked($clinic, $payrollId) as $entry) {
            $today = now($entry->time_zone ?: 'UTC')->toDateString();
            if (! $entry->procedure_id || ! $entry->has_evidence || $entry->status !== 'approved' || $entry->accrued_on > $today) {
                return false;
            }
            if (! $this->open($clinic, (int) $entry->legal_entity_id, [$entry->accrued_on, $today])) {
                return false;
            }
        }

        return true;
    }

    /** Call inside the payment transaction, after the payroll itself is marked paid. */
    public function markPaid(User $actor, Clinic $clinic, int $payrollId, string $reference): void
    {
        foreach ($this->linked($clinic, $payrollId) as $entry) {
            DB::table('doctor_commission_entries')->where('clinic_id', $clinic->id)->where('id', $entry->id)->update(['status' => 'paid']);
            $log = $this->audit->record('doctor_commission.pay', 'doctor_commission_entry', $entry->id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, ['status' => ['approved', 'paid'], 'evidence' => [null, $reference],
                'branch_id' => [null, (string) $entry->branch_id], 'payroll_id' => [null, (string) $payrollId]]);
        }
    }

    /** Whether the accounting periods allow this payroll's paid commissions to go back to approved. */
    public function returnable(Clinic $clinic, int $payrollId): bool
    {
        foreach ($this->linked($clinic, $payrollId) as $entry) {
            if ($entry->status === 'paid' && ! $this->open($clinic, (int) $entry->legal_entity_id, [$entry->accrued_on])) {
                return false;
            }
        }

        return true;
    }

    /** Call inside the reversal, before the payroll itself leaves paid. */
    public function markUnpaid(User $actor, Clinic $clinic, int $payrollId, string $reference): void
    {
        foreach ($this->linked($clinic, $payrollId) as $entry) {
            if ($entry->status !== 'paid') {
                continue;
            }
            DB::table('doctor_commission_entries')->where('clinic_id', $clinic->id)->where('id', $entry->id)->update(['status' => 'approved']);
            $log = $this->audit->record('doctor_commission.pay_reversed', 'doctor_commission_entry', $entry->id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, ['status' => ['paid', 'approved'], 'evidence' => [null, $reference],
                'branch_id' => [null, (string) $entry->branch_id], 'payroll_id' => [null, (string) $payrollId]]);
        }
    }

    /** @param array<int, string> $days each must fall in exactly one accounting period, and it open */
    private function open(Clinic $clinic, int $entity, array $days): bool
    {
        foreach (array_unique($days) as $day) {
            $statuses = DB::table('accounting_periods')->where('clinic_id', $clinic->id)->where('legal_entity_id', $entity)
                ->whereNull('deleted_at')->where('starts_on', '<=', $day)
                ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $day))->lockForUpdate()->pluck('status');
            if ($statuses->all() !== ['open']) {
                return false;
            }
        }

        return true;
    }

    /** True while a draft or approved payroll holds the entry. */
    public function held(int $clinicId, int $entryId): bool
    {
        return DB::table('payroll_items as i')
            ->join('payrolls as p', fn ($join) => $join->on('p.clinic_id', '=', 'i.clinic_id')->on('p.id', '=', 'i.payroll_id'))
            ->where('i.clinic_id', $clinicId)->where('i.commission_entry_id', $entryId)->whereIn('p.status', ['draft', 'approved'])->exists();
    }

    private function contractEvidence(Builder $query): Builder
    {
        return $query->from('doctor_compensation_contracts as c')->whereColumn('c.clinic_id', 'e.clinic_id')
            ->whereColumn('c.id', 'e.contract_id')->whereColumn('c.dentist_id', 'e.dentist_id')
            ->whereColumn('c.currency_code', 'e.currency_code')->whereColumn('c.legal_entity_id', 'b.legal_entity_id')
            ->whereNotNull('c.approved_by')->whereRaw('length(trim(c.signed_reference)) > 0')
            ->whereColumn('c.signed_on', '<=', 'e.accrued_on')->whereColumn('c.effective_from', '<=', 'e.accrued_on')
            ->where(fn ($q) => $q->whereNull('c.effective_to')->orWhereColumn('c.effective_to', '>=', 'e.accrued_on'));
    }

    /** @return list<stdClass> */
    private function linked(Clinic $clinic, int $payrollId): array
    {
        return array_values(DB::table('payroll_items as i')
            ->join('doctor_commission_entries as e', fn ($join) => $join->on('e.clinic_id', '=', 'i.clinic_id')->on('e.id', '=', 'i.commission_entry_id'))
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'e.clinic_id')->on('b.id', '=', 'e.branch_id'))
            ->where('i.clinic_id', $clinic->id)->where('i.payroll_id', $payrollId)->orderBy('e.id')
            ->select(['e.id', 'e.status', 'e.accrued_on', 'e.branch_id', 'b.legal_entity_id', 'b.time_zone', 'e.procedure_id'])
            ->selectSub(fn ($q) => $this->contractEvidence($q)->selectRaw('count(*)'), 'has_evidence')->get()->all());
    }
}
