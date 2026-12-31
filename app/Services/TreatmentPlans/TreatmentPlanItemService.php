<?php

namespace App\Services\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\TreatmentPlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\TreatmentPlanItemPolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Adds, edits, completes and cancels the items of a treatment plan, and carries out the plan-link rules for the plan
 * service (accepting a plan accepts its proposed items, cancelling or rejecting it cancels its open items, a new version
 * copies the open items). The plan's primary dentist adds, edits and completes; cancelling needs only its permission.
 * One transaction per action with the patient row locked; every move writes its history event; audit records ids, status
 * and field names only, never the diagnosis or the fee. Nothing is deleted.
 */
final class TreatmentPlanItemService
{
    private const EVENTS = ['create' => 'created', 'update' => 'updated', 'accept' => 'accepted', 'complete' => 'completed', 'cancel' => 'cancelled'];

    public function __construct(
        private readonly TreatmentPlanItemPolicy $policy,
        private readonly TreatmentPlanPolicy $planPolicy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
        private readonly TreatmentPlanItemToothService $teeth,
    ) {}

    /** The visible plan of the branch (locked when asked). */
    public function plan(User $actor, ClinicBranch $branch, int $planId, bool $lock = false): TreatmentPlan
    {
        $this->policy->authorize($actor, $branch, 'view');
        $query = TreatmentPlan::forBranch($branch->clinic_id, $branch->id)
            ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($planId);
    }

    /** @return Builder<TreatmentPlanItem> */
    public function visible(User $actor, ClinicBranch $branch, int $planId): Builder
    {
        $plan = $this->plan($actor, $branch, $planId);

        return TreatmentPlanItem::query()->where('treatment_plan_items.clinic_id', $plan->clinic_id)->where('treatment_plan_items.plan_id', $plan->id);
    }

    public function detail(User $actor, ClinicBranch $branch, int $planId, int $id): TreatmentPlanItem
    {
        $row = $this->visible($actor, $branch, $planId)->findOrFail($id);
        $row->setRelation('events', $row->events()->where('clinic_id', $branch->clinic_id)->get());

        return $row;
    }

    /** @return array<string, int> Number of items of the plan per status. */
    public function counts(TreatmentPlan $plan): array
    {
        $counts = array_fill_keys(TreatmentPlanItemStatus::values(), 0);
        foreach (DB::table('treatment_plan_items')->where(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $counts[(string) $status] = (int) $n;
        }

        return $counts;
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, int $planId, array $data): TreatmentPlanItem
    {
        return $this->write($actor, $branch, $planId, 'create', null, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $planId, int $id, array $data): TreatmentPlanItem
    {
        return $this->write($actor, $branch, $planId, 'update', $id, $data);
    }

    public function act(User $actor, ClinicBranch $branch, int $planId, string $action, int $id): TreatmentPlanItem
    {
        return $this->write($actor, $branch, $planId, $action, $id, []);
    }

    /** @param array<string, mixed> $data Validated by TreatmentPlanItemRequest. */
    private function write(User $actor, ClinicBranch $branch, int $planId, string $action, ?int $id, array $data): TreatmentPlanItem
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $planId, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $plan = $this->plan($actor, $branch, $planId, true);
                if (in_array($action, TreatmentPlanItemPolicy::DENTIST_ACTIONS, true)) {
                    abort_unless($this->planPolicy->isPrimaryDentist($actor, $branch, $plan->primary_dentist_id), 403);
                }
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($plan->patient_id);
                // A closed patient (deceased or merged) gets no new item or edit, but an open item can still be cancelled.
                if ($action !== 'cancel' && in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $changed = [];
                // Teeth are links beside the item: null means the caller did not send them.
                $teeth = isset($data['tooth_ids']) ? array_values(array_map(intval(...), (array) $data['tooth_ids'])) : null;
                unset($data['tooth_ids']);
                $teethOnly = $action === 'update' && $teeth !== null && $data === [];
                if ($action === 'create') {
                    $this->requirePlan($plan, [TreatmentPlanStatus::Draft]);
                    $this->assertDiagnosis($actor, $branch, $plan, (int) $data['diagnosis_id']);
                    $row = new TreatmentPlanItem;
                    $row->fill(array_intersect_key($data, array_flip(['clinic_service_id', 'estimated_fee', 'currency_code', 'priority'])));
                    $row->forceFill(['clinic_id' => $plan->clinic_id, 'branch_id' => $plan->branch_id, 'patient_id' => $plan->patient_id, 'plan_id' => $plan->id,
                        'diagnosis_id' => (int) $data['diagnosis_id'], 'status' => TreatmentPlanItemStatus::Proposed, 'created_by' => $actor->id,
                        'created_at' => Carbon::now('UTC')]);
                    $this->validateContent($plan, $row);
                    $previous = null;
                    $changed = ['clinic_service_id', 'estimated_fee', 'currency_code', 'priority'];
                } else {
                    $row = TreatmentPlanItem::where(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id])->lockForUpdate()->findOrFail((int) $id);
                    $previous = $row->status->value;
                    if ($action === 'update') {
                        $this->requirePlan($plan, [TreatmentPlanStatus::Draft]);
                        if ($row->status !== TreatmentPlanItemStatus::Proposed) {
                            throw ValidationException::withMessages(['status' => __('Only a proposed item can be edited.')]);
                        }
                        if ($data === [] && $teeth === null) {
                            throw ValidationException::withMessages(['treatment_plan_item' => __('Nothing to change.')]);
                        }
                        $row->fill($data);
                        $changed = array_keys($row->getDirty());
                        if (! $teethOnly) {
                            $this->validateContent($plan, $row);
                        }
                    } else {
                        $target = $action === 'complete' ? TreatmentPlanItemStatus::Done : TreatmentPlanItemStatus::Cancelled;
                        if (! $row->status->canBecome($target)) {
                            throw ValidationException::withMessages(['status' => __('Invalid treatment plan item transition.')]);
                        }
                        $this->requirePlan($plan, $action === 'complete' ? [TreatmentPlanStatus::InProgress]
                            : [TreatmentPlanStatus::Draft, TreatmentPlanStatus::Proposed, TreatmentPlanStatus::Accepted, TreatmentPlanStatus::InProgress]);
                        if ($action === 'cancel' && $this->hasLiveProcedure($row)) {
                            throw ValidationException::withMessages(['status' => __('A plan item with session procedures cannot be cancelled.')]);
                        }
                        $row->status = $target;
                    }
                }

                throw_unless($row->save(), new RuntimeException('Treatment plan item save failed.'));
                if ($action !== 'update') {
                    $this->event($row, $previous, $row->status->value, $actor->id);
                }
                // A change to the teeth alone is audited as teeth, not as an item update.
                if (! $teethOnly) {
                    $this->record($actor, (int) $branch->clinic_id, $row, $action, $previous, $changed);
                }
                if ($teeth !== null) {
                    $this->teeth->sync($actor, $branch, $row, $teeth);
                }

                return $row;
            }, 3);
        } catch (QueryException) {
            // A SQL exception can contain bound values. Never propagate its message or chain.
            throw new RuntimeException('Treatment plan item transaction failed.');
        }
    }

    /** Session-procedure rule (table 79): an item that a performed, planned or signed procedure uses is not cancelled. */
    public function hasLiveProcedure(TreatmentPlanItem $item): bool
    {
        return DB::table('session_procedures')->where(['clinic_id' => $item->clinic_id, 'plan_item_id' => $item->id])->where('status', '!=', 'entered_in_error')->exists();
    }

    /** @param list<TreatmentPlanStatus> $allowed */
    private function requirePlan(TreatmentPlan $plan, array $allowed): void
    {
        if (! in_array($plan->status, $allowed, true)) {
            throw ValidationException::withMessages(['plan_id' => __('The treatment plan is not in a state that allows this.')]);
        }
    }

    /** The diagnosis is the plan patient's own, open, at this branch, and the user may view diagnoses. */
    private function assertDiagnosis(User $actor, ClinicBranch $branch, TreatmentPlan $plan, int $diagnosisId): void
    {
        abort_unless($this->policy->mayViewDiagnoses($actor, $branch), 403);
        $open = DB::table('diagnoses')->where(['clinic_id' => $plan->clinic_id, 'branch_id' => $plan->branch_id, 'patient_id' => $plan->patient_id, 'id' => $diagnosisId])
            ->whereIn('status', ['provisional', 'confirmed'])->exists();
        if (! $open) {
            throw ValidationException::withMessages(['diagnosis_id' => __('Choose an open diagnosis of this patient.')]);
        }
    }

    /** Rules that read other tables: service, currency, fee decimals and one currency per plan. */
    private function validateContent(TreatmentPlan $plan, TreatmentPlanItem $row): void
    {
        if ($row->getKey() === null || $row->isDirty('clinic_service_id')) {
            $active = DB::table('clinic_services')->where(['clinic_id' => $plan->clinic_id, 'id' => $row->clinic_service_id, 'is_active' => 1])->exists();
            if (! $active) {
                throw ValidationException::withMessages(['clinic_service_id' => __('Choose an active clinic service.')]);
            }
        }
        $currency = DB::table('currencies')->where(['code' => $row->currency_code, 'is_active' => 1])->first(['minor_units']);
        if ($currency === null) {
            throw ValidationException::withMessages(['currency_code' => __('Choose an active currency.')]);
        }
        $fee = (string) ($row->getAttributes()['estimated_fee'] ?? '0');
        $decimals = str_contains($fee, '.') ? strlen(rtrim(substr($fee, (int) strpos($fee, '.') + 1), '0')) : 0;
        if ($decimals > (int) $currency->minor_units) {
            throw ValidationException::withMessages(['estimated_fee' => __('This currency does not allow that many decimal places.')]);
        }
        $other = DB::table('treatment_plan_items')->where(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id])->where('status', '!=', 'cancelled')
            ->when($row->getKey() !== null, fn ($q) => $q->where('id', '!=', $row->getKey()))->where('currency_code', '!=', $row->currency_code)->exists();
        if ($other) {
            throw ValidationException::withMessages(['currency_code' => __('All items of a treatment plan use one currency.')]);
        }
    }

    /** Plan-link rule: accepting a plan accepts all its proposed items in the same transaction. */
    public function acceptProposed(User $actor, TreatmentPlan $plan): void
    {
        $this->moveAll($actor, $plan, 'proposed', TreatmentPlanItemStatus::Accepted, 'accept');
    }

    /** Plan-link rule: cancelling or rejecting a plan cancels its open items in the same transaction. */
    public function cancelOpen(User $actor, TreatmentPlan $plan): void
    {
        $this->moveAll($actor, $plan, ['proposed', 'accepted'], TreatmentPlanItemStatus::Cancelled, 'cancel');
    }

    /**
     * @param  string|list<string>  $from
     */
    private function moveAll(User $actor, TreatmentPlan $plan, string|array $from, TreatmentPlanItemStatus $to, string $action): void
    {
        $items = TreatmentPlanItem::where(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id])->whereIn('status', (array) $from)->orderBy('id')->lockForUpdate()->get();
        foreach ($items as $item) {
            $previous = $item->status->value;
            $item->status = $to;
            throw_unless($item->save(), new RuntimeException('Treatment plan item save failed.'));
            $this->event($item, $previous, $to->value, $actor->id);
            $this->record($actor, (int) $plan->clinic_id, $item, $action, $previous, []);
        }
    }

    /** Plan-link rule: a new version copies the open items (as proposed) of the plan it replaces. */
    public function copyOpen(User $actor, TreatmentPlan $from, TreatmentPlan $to): void
    {
        $items = TreatmentPlanItem::where(['clinic_id' => $from->clinic_id, 'plan_id' => $from->id])->whereIn('status', ['proposed', 'accepted'])->orderBy('priority')->orderBy('id')->get();
        foreach ($items as $source) {
            $copy = new TreatmentPlanItem;
            $copy->fill($source->only(['clinic_service_id', 'estimated_fee', 'currency_code', 'priority']));
            $copy->forceFill(['clinic_id' => $to->clinic_id, 'branch_id' => $to->branch_id, 'patient_id' => $to->patient_id, 'plan_id' => $to->id,
                'diagnosis_id' => $source->diagnosis_id, 'status' => TreatmentPlanItemStatus::Proposed, 'created_by' => $actor->id, 'created_at' => Carbon::now('UTC')]);
            throw_unless($copy->save(), new RuntimeException('Treatment plan item save failed.'));
            $this->event($copy, null, 'proposed', $actor->id);
            $this->teeth->copy($actor, $source, $copy);
            $this->record($actor, (int) $to->clinic_id, $copy, 'create', null, ['clinic_service_id', 'estimated_fee', 'currency_code', 'priority']);
        }
    }

    private function event(TreatmentPlanItem $item, ?string $from, string $to, int $actorId): void
    {
        DB::table('treatment_plan_item_events')->insert(['clinic_id' => $item->clinic_id, 'item_id' => $item->id, 'from_status' => $from,
            'to_status' => $to, 'actor_id' => $actorId, 'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
    }

    /** @param list<string> $changed */
    private function record(User $actor, int $clinicId, TreatmentPlanItem $row, string $action, ?string $previous, array $changed): void
    {
        $auditId = $this->audit->record('treatment_plan_item.'.self::EVENTS[$action], 'treatment_plan_item', $row->id, $actor, clinicId: $clinicId);
        $changes = ['status' => [$previous, $row->status->value]];
        if ($action === 'create') {
            $changes['plan_id'] = [null, (string) $row->plan_id];
        }
        // Field names only: never the diagnosis, and no fee value.
        foreach (array_diff($changed, array_keys($changes)) as $field) {
            $changes[$field] = [null, 'changed'];
        }
        $this->audit->recordChanges($auditId, $changes);
    }
}
