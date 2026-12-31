<?php

namespace App\Services\Patients;

use App\Enums\BranchStatus;
use App\Enums\PatientBranchRequestStatus as Status;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\ClinicSetting;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Patients\PatientBranchRequest;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientBranchRequestPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\PatientBranchAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Table 190. The source branch is the patient's home branch; it drafts, submits and cancels. The destination branch
 * accepts, rejects, starts and completes. Accepting issues or links a referral grant under the existing grant rules.
 * Every change is one transaction with its audit record; `reason` is never audited.
 */
final class PatientBranchRequestService
{
    public const SUBMITTED_DAYS = 14;

    public const GRANT_DAYS = 30;

    /** action => [allowed states, ability, side of the branch: source, destination or either] */
    private const ACTIONS = [
        'submit' => [[Status::Draft], 'update', 'source'],
        'accept' => [[Status::Submitted], 'review', 'destination'],
        'reject' => [[Status::Submitted], 'review', 'destination'],
        'start' => [[Status::Accepted], 'review', 'destination'],
        'complete' => [[Status::InProgress], 'review', 'destination'],
        'cancel' => [[Status::Draft, Status::Submitted, Status::Accepted, Status::InProgress], 'update', 'either'],
    ];

    public function __construct(
        private readonly PatientBranchRequestPolicy $policy,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly PatientBranchAccessService $grants,
        private readonly AuditTrail $audit,
        private readonly PatientBranchRequestEvents $events,
    ) {}

    /**
     * Rows the acting branch may see: its own, and those sent to it once they left draft.
     *
     * @return Builder<PatientBranchRequest>
     */
    public function visible(ClinicBranch $branch): Builder
    {
        return PatientBranchRequest::query()->where('patient_branch_requests.clinic_id', $branch->clinic_id)
            ->where(fn (Builder $side) => $side->where('source_branch_id', $branch->id)
                ->orWhere(fn (Builder $incoming) => $incoming->where('destination_branch_id', $branch->id)
                    ->whereNotNull('expires_at')));
    }

    /**
     * The buttons the actor gets for one row. Grant authority for accepting is checked again when accepting.
     *
     * @param  array{view: bool, create: bool, update: bool, review: bool, sensitive: bool}  $can
     * @return list<string>
     */
    public function actions(PatientBranchRequest $row, ClinicBranch $branch, array $can): array
    {
        $actions = [];
        foreach (self::ACTIONS as $action => [$states, $ability, $side]) {
            if ($can[$ability] && in_array($row->status, $states, true) && $this->onSide($row, $branch, $side)) {
                $actions[] = $action;
            }
        }
        if ($can['update'] && $row->status === Status::Draft && $row->source_branch_id === (int) $branch->id) {
            array_unshift($actions, 'edit');
        }

        return $actions;
    }

    /** @param array<string, mixed> $data patient_no, destination_branch_id, request_type, purpose, reason */
    public function create(User $actor, ClinicBranch $branch, array $data): PatientBranchRequest
    {
        return DB::transaction(function () use ($actor, $branch, $data): PatientBranchRequest {
            $can = $this->authorize($actor, $branch, 'create');
            $patient = Patient::query()->where('clinic_id', $branch->clinic_id)->where('registered_at_branch_id', $branch->id)
                ->where('status', PatientStatus::Active->value)->where('patient_no', $data['patient_no'])->first();
            if ($patient === null) {
                $this->refuse('patient_no', __('No active patient of this branch has that number.'));
            }
            $destination = $this->destination($branch, (int) $data['destination_branch_id']);
            $this->noOpenRequest($branch, $patient->id, $destination->id);

            $now = $this->now();
            $row = (new PatientBranchRequest)->forceFill([
                'clinic_id' => $branch->clinic_id,
                'patient_id' => $patient->id,
                'source_branch_id' => $branch->id,
                'destination_branch_id' => $destination->id,
                'request_type' => $data['request_type'],
                'purpose' => $data['purpose'],
                'reason' => $can['sensitive'] ? ($data['reason'] ?? null) : null,
                'status' => Status::Draft,
                'requested_by' => $actor->id,
                'requested_at' => $now,
                'version' => 1,
            ]);
            $row->save();
            $this->record($actor, $branch, $row, 'created', null);

            return $row;
        }, 3);
    }

    /** @param array<string, mixed> $data destination_branch_id, request_type, purpose, reason, version */
    public function update(User $actor, ClinicBranch $branch, int $id, array $data): PatientBranchRequest
    {
        return DB::transaction(function () use ($actor, $branch, $id, $data): PatientBranchRequest {
            $can = $this->authorize($actor, $branch, 'update');
            $row = $this->locked($branch, $id, (int) $data['version']);
            abort_unless($row->source_branch_id === (int) $branch->id, 403);
            if ($row->status !== Status::Draft) {
                $this->refuse('request', __('Only a draft can be edited.'));
            }
            $destination = $this->destination($branch, (int) $data['destination_branch_id']);
            $this->noOpenRequest($branch, $row->patient_id, $destination->id, $row->id);

            $row->forceFill([
                'destination_branch_id' => $destination->id,
                'request_type' => $data['request_type'],
                'purpose' => $data['purpose'],
                // Without sensitive access the stored reason is neither shown nor replaced.
                'reason' => $can['sensitive'] ? ($data['reason'] ?? null) : $row->reason,
                'version' => $row->version + 1,
            ])->save();
            $this->record($actor, $branch, $row, 'updated', Status::Draft);

            return $row;
        }, 3);
    }

    public function act(User $actor, ClinicBranch $branch, int $id, string $action, int $version): PatientBranchRequest
    {
        abort_unless(isset(self::ACTIONS[$action]), 404);
        [$states, $ability, $side] = self::ACTIONS[$action];
        $this->expireDue($actor, $branch);

        return DB::transaction(function () use ($actor, $branch, $id, $action, $version, $states, $ability, $side): PatientBranchRequest {
            $this->authorize($actor, $branch, $ability);
            $row = $this->locked($branch, $id, $version);
            abort_unless($this->onSide($row, $branch, $side), 403);
            if (! in_array($row->status, $states, true)) {
                $this->refuse('request', __('This action is not allowed in the current state.'));
            }
            $from = $row->status;
            $now = $this->now();
            match ($action) {
                'submit' => $this->submit($row, $branch, $now),
                'accept' => $this->accept($actor, $row, $now),
                'reject' => $row->forceFill(['status' => Status::Rejected, 'reviewed_by' => $actor->id, 'reviewed_at' => $now]),
                'start' => $this->start($row),
                'complete' => $row->forceFill(['status' => Status::Completed, 'completed_at' => $now]),
                default => $row->forceFill(['status' => Status::Cancelled]),
            };
            $row->forceFill(['version' => $row->version + 1])->save();
            if (in_array($action, ['complete', 'cancel'], true)) {
                $this->endOwnGrant($actor, $row, $branch);
            }
            $this->record($actor, $branch, $row, [
                'submit' => 'submitted', 'accept' => 'accepted', 'reject' => 'rejected',
                'start' => 'started', 'complete' => 'completed', 'cancel' => 'cancelled',
            ][$action], $from);

            return $row;
        }, 3);
    }

    /** Applies elapsed expiry. Called before the list is read and before any action. */
    public function expireDue(User $actor, ClinicBranch $branch): void
    {
        $this->authorize($actor, $branch, 'view');
        DB::transaction(function () use ($actor, $branch): void {
            $clinicId = $branch->clinic_id;
            $due = PatientBranchRequest::query()->where('clinic_id', $clinicId)
                ->whereIn('status', [Status::Submitted->value, Status::Accepted->value, Status::InProgress->value])
                ->whereNotNull('expires_at')->where('expires_at', '<=', $this->now()->toDateTimeString())->get();
            foreach ($due as $row) {
                $from = $row->status;
                $row->forceFill(['status' => Status::Expired, 'version' => $row->version + 1])->save();
                $this->record($actor, $branch, $row, 'expired', $from);
            }
        }, 3);
    }

    private function submit(PatientBranchRequest $row, ClinicBranch $branch, CarbonImmutable $now): void
    {
        $this->destination($branch, $row->destination_branch_id);
        $this->sharingEnabled($row->clinic_id);
        if (! Patient::query()->where('clinic_id', $row->clinic_id)->where('registered_at_branch_id', $row->source_branch_id)
            ->where('status', PatientStatus::Active->value)->whereKey($row->patient_id)->exists()) {
            $this->refuse('request', __('The patient is not an active patient of the source branch.'));
        }
        $row->forceFill(['status' => Status::Submitted, 'requested_at' => $now, 'expires_at' => $now->addDays(self::SUBMITTED_DAYS)]);
    }

    private function accept(User $actor, PatientBranchRequest $row, CarbonImmutable $now): void
    {
        $source = $this->branch($row->clinic_id, $row->source_branch_id);
        $destination = $this->destination($source, $row->destination_branch_id);
        $this->sharingEnabled($row->clinic_id);
        if (! $this->grantPolicy->create($actor, $source, $destination, $row->patient_id)) {
            $this->refuse('request', __('Accepting needs permission to grant access at both branches and an active patient of the source branch.'));
        }
        $grant = PatientBranchAccess::query()->effective()->where(['clinic_id' => $row->clinic_id,
            'patient_id' => $row->patient_id, 'branch_id' => $destination->id])->first();
        if ($grant === null) {
            $grant = $this->grants->grant($row->clinic_id, $source->id, $row->patient_id, $destination->id, [
                'grant_basis' => 'referral', 'purpose' => 'referral',
                'expires_at' => $now->addDays(self::GRANT_DAYS)->toDateTimeString(),
            ]);
            // Equal stamps mark the grant as issued by this request (see endOwnGrant).
            $now = $grant->granted_at;
        }
        $row->forceFill([
            'status' => Status::Accepted, 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'accepted_at' => $now,
            'accepted_access_grant_id' => $grant->id, 'expires_at' => $grant->expires_at,
        ]);
    }

    private function start(PatientBranchRequest $row): void
    {
        if (! PatientBranchAccess::query()->effective()->where('clinic_id', $row->clinic_id)->whereKey($row->accepted_access_grant_id)->exists()) {
            $this->refuse('request', __('The access grant of this request is no longer active.'));
        }
        $row->forceFill(['status' => Status::InProgress]);
    }

    /** Ends only the grant this request issued: same reviewer and the same moment. A linked earlier grant stays. */
    private function endOwnGrant(User $actor, PatientBranchRequest $row, ClinicBranch $operating): void
    {
        if ($row->accepted_access_grant_id === null) {
            return;
        }
        $grant = PatientBranchAccess::query()->where('clinic_id', $row->clinic_id)->whereKey($row->accepted_access_grant_id)->first();
        if ($grant !== null && $grant->grant_status === 'active' && $grant->grant_basis === 'referral'
            && $grant->granted_by === $row->reviewed_by && $row->accepted_at !== null && $grant->granted_at->equalTo($row->accepted_at)) {
            $this->grants->endForRequest($actor, $grant, $operating);
        }
    }

    private function onSide(PatientBranchRequest $row, ClinicBranch $branch, string $side): bool
    {
        $source = $row->source_branch_id === (int) $branch->id;
        // A draft, or a draft cancelled before submission, is the source branch's alone.
        $destination = $row->destination_branch_id === (int) $branch->id && $row->expires_at !== null;

        return match ($side) {
            'source' => $source,
            'destination' => $destination,
            default => $source || $destination,
        };
    }

    /** @return array{view: bool, create: bool, update: bool, review: bool, sensitive: bool} */
    private function authorize(User $actor, ClinicBranch $branch, string $ability): array
    {
        $can = $this->policy->abilities($actor, $branch);
        abort_unless($can[$ability], 403);

        return $can;
    }

    private function locked(ClinicBranch $branch, int $id, int $version): PatientBranchRequest
    {
        $row = $this->visible($branch)->lockForUpdate()->findOrFail($id);
        if ($row->version !== $version) {
            $this->refuse('request', __('This request has changed. Reload the page and try again.'));
        }

        return $row;
    }

    private function branch(int $clinicId, int $id): ClinicBranch
    {
        return ClinicBranch::query()->where('clinic_id', $clinicId)->findOrFail($id);
    }

    private function destination(ClinicBranch $source, int $id): ClinicBranch
    {
        $destination = ClinicBranch::query()->where('clinic_id', $source->clinic_id)->whereKey($id)->first();
        $source = $this->branch((int) $source->clinic_id, (int) $source->id);
        if ($destination === null || $destination->id === $source->id
            || $destination->status !== BranchStatus::Active || $source->status !== BranchStatus::Active) {
            $this->refuse('destination_branch_id', __('Choose another active branch of this clinic.'));
        }
        if ($destination->country_iso2 !== $source->country_iso2) {
            $this->refuse('destination_branch_id', __('Requests between branches in different countries are not allowed.'));
        }

        return $destination;
    }

    private function sharingEnabled(int $clinicId): void
    {
        if (! ClinicSetting::query()->where('clinic_id', $clinicId)->where('cross_branch_patient_access_enabled', true)->exists()) {
            $this->refuse('request', __('Cross-branch patient access is turned off for this clinic.'));
        }
    }

    private function noOpenRequest(ClinicBranch $branch, int $patientId, int $destinationId, ?int $except = null): void
    {
        if (PatientBranchRequest::query()->where(['clinic_id' => $branch->clinic_id, 'patient_id' => $patientId, 'destination_branch_id' => $destinationId])
            ->whereIn('status', array_map(fn (Status $status) => $status->value, Status::open()))
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))->exists()) {
            $this->refuse('destination_branch_id', __('An open request already exists for this patient and branch.'));
        }
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }

    private function record(User $actor, ClinicBranch $branch, PatientBranchRequest $row, string $event, ?Status $from): void
    {
        if ($from !== $row->status) {
            $this->events->append($actor, $branch, $row, $event, $from);
        }
        $log = $this->audit->record('patient_branch_request.'.$event, 'patient_branch_request', $row->id, $actor, clinicId: $row->clinic_id);
        $this->audit->recordChanges($log, [
            'status' => [$from?->value, $row->status->value],
            'patient_id' => [null, (string) $row->patient_id],
            'source_branch_id' => [null, (string) $row->source_branch_id],
            'destination_branch_id' => [null, (string) $row->destination_branch_id],
            'request_type' => [null, $row->request_type->value],
            'purpose' => [null, $row->purpose->value],
            'accepted_access_grant_id' => [null, $row->accepted_access_grant_id === null ? null : (string) $row->accepted_access_grant_id],
            'version' => [null, (string) $row->version],
        ]);
    }
}
