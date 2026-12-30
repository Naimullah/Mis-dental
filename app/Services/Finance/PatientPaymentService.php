<?php

namespace App\Services\Finance;

use App\Enums\DocumentType;
use App\Enums\PatientPaymentStatus as Status;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentMethod;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientPaymentPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\DocumentNumberSequences\DocumentNumberAllocator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class PatientPaymentService
{
    public function __construct(
        private PatientPaymentPolicy $policy,
        private PatientBranchAccessPolicy $patients,
        private DocumentNumberAllocator $numbers,
        private AuditTrail $audit,
        private AccountBalanceService $balances,
    ) {}

    /** @return Builder<PatientPayment> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return PatientPayment::query()->where('clinic_id', $branch->clinic_id)->where('collected_at_branch_id', $branch->id);
    }

    public function accounts(User $actor, ClinicBranch $branch): QueryBuilder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return DB::table('financial_accounts')->where('clinic_id', $branch->clinic_id)->where('legal_entity_id', $branch->legal_entity_id)->whereNull('deleted_at')->where('is_active', true)->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id));
    }

    /** @return Builder<Patient> */
    public function patients(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return $this->patients->clinicalPatients($branch)->where('patients.status', '!=', PatientStatus::Merged->value);
    }

    private function reject(string $field = 'payment'): never
    {
        throw ValidationException::withMessages([$field => __('Invalid payment or unavailable selection.')]);
    }

    /** @param array<string, mixed> $data Input validated by PatientPaymentRequest. */
    public function change(User $actor, ClinicBranch $branch, string $action, array $data, ?int $id = null): void
    {
        DB::transaction(function () use ($actor, $branch, $action, $data, $id) {
            abort_unless(in_array($action, ['create', 'update', 'post', 'reverse'], true), 403);
            $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
            $this->policy->authorize($actor, $branch, $action);
            if ($action !== 'reverse' && ($branch->getRawOriginal('status') === 'closed' || ! DB::table('clinic_legal_entities')->where('clinic_id', $branch->clinic_id)->where('id', $branch->legal_entity_id)->where('registration_status', 'registered')->exists())) {
                $this->reject();
            }
            $scope = $this->visible($actor, $branch);
            $create = $action === 'create';
            $row = $create ? new PatientPayment : $scope->lockForUpdate()->findOrFail($id);
            $before = $row->status;
            $now = now()->utc();
            if (! $create && $before !== ($action === 'reverse' ? Status::Posted : Status::Pending)) {
                $this->reject();
            }
            if ($action === 'reverse') {
                if (DB::table('payment_allocations')->where('clinic_id', $branch->clinic_id)->where('payment_id', $row->id)->exists()) {
                    $this->reject();
                }
                // A refund that is not rejected has this money, or is about to.
                if (Schema::hasTable('patient_refunds') && DB::table('patient_refunds')->where('clinic_id', $branch->clinic_id)->where('payment_id', $row->id)->where('status', '<>', 'rejected')->exists()) {
                    $this->reject();
                }
                $row->status = Status::Reversed;
                $row->reversed_at = $now;
                $row->reversal_reason = $data['reversal_reason'];
            } else {
                $account = $this->accounts($actor, $branch)->where('id', $data['financial_account_id'] ?? $row->financial_account_id)->lockForUpdate()->first();
                if (! $account) {
                    $this->reject('financial_account_id');
                }
                $patient = $data['patient_id'] ?? $row->patient_id;
                if (! $this->patients($actor, $branch)->whereKey($patient)->exists()) {
                    $this->reject('patient_id');
                }
                $method = $data['payment_method'] ?? $row->payment_method;
                if (! PaymentMethod::active()->whereKey($method)->exists()) {
                    $this->reject('payment_method');
                }
                $minor = DB::table('currencies')->where('code', $account->currency_code)->where('is_active', true)->value('minor_units');
                if ($minor === null || $minor > 4) {
                    $this->reject('financial_account_id');
                }
                if ($action === 'post') {
                    $row->status = Status::Posted;
                } else {
                    $amount = BigDecimal::of($data['amount'])->toScale($minor, RoundingMode::HalfUp);
                    if (! $amount->isPositive()) {
                        $this->reject('amount');
                    }
                    $this->balances->checkPrecision($amount);
                    $row->amount = (string) $amount;
                    $row->external_reference = $data['external_reference'] ?? null;
                    if ($create) {
                        $row->forceFill(['clinic_id' => $branch->clinic_id, 'collected_at_branch_id' => $branch->id, 'patient_id' => (int) $patient, 'financial_account_id' => $account->id, 'currency_code' => $account->currency_code, 'payment_method' => $method, 'received_by' => $actor->id, 'idempotency_key' => $data['idempotency_key']]);
                        $existing = PatientPayment::where('clinic_id', $branch->clinic_id)->where('idempotency_key', $row->idempotency_key)->first();
                        if ($existing) {
                            foreach (array_keys($row->getAttributes()) as $key) {
                                if ($row->$key !== $existing->$key) {
                                    $this->reject('idempotency_key');
                                }
                            }

                            return;
                        }
                        try {
                            $row->receipt_no = $this->numbers->allocate($branch->clinic_id, $branch->id, DocumentType::Receipt, $now->copy(), $actor);
                        } catch (\DomainException|\OverflowException) {
                            $this->reject('receipt_no');
                        }
                        if (strlen($row->receipt_no) > 40 || PatientPayment::query()->where('clinic_id', $branch->clinic_id)->where('receipt_no', $row->receipt_no)->exists()) {
                            $this->reject('receipt_no');
                        }
                        $row->paid_at = $now;
                        $row->status = Status::Pending;
                    }
                }
            }
            if (! $row->isDirty()) {
                return;
            }
            $changes = array_keys($row->getDirty());
            try {
                if (in_array($action, ['post', 'reverse'], true)) {
                    $this->balances->saveTransition($row);
                } else {
                    $row->saveOrFail();
                }
            } catch (QueryException) {
                throw new \RuntimeException('Payment write failed.');
            }
            $event = $this->audit->record('patient_payment.'.$action, 'patient_payment', $row->id, $actor, clinicId: $branch->clinic_id);
            $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'status' => [$before?->value, $row->status->value], 'financial_account_id' => [null, (string) $row->financial_account_id], 'changed_fields' => [null, implode(',', array_diff($changes, ['reversal_reason', 'idempotency_key']))]]);
        }, 3);
    }
}
