<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\CrossBorderAccess\CrossBorderAccessApproval;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Submit, approve, deny and revoke cross-border approvals. Deliberately offers no "is sharing
 * allowed?" check: sharing stays denied until a separate legal and residency policy is approved.
 * The clinic row is locked first, so two decisions cannot race.
 */
class CrossBorderApprovals
{
    public const LOCAL_FORMAT = 'Y-m-d\TH:i';

    private const EVENTS = ['approved' => 'approved', 'denied' => 'denied', 'revoked' => 'revoked'];

    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string, string> $input validated by SubmitCrossBorderApprovalRequest; times are UTC */
    public function submit(User $actor, Clinic $clinic, array $input): CrossBorderAccessApproval
    {
        Gate::forUser($actor)->authorize(Permission::SUBMIT_CROSS_BORDER_APPROVALS);

        return DB::transaction(function () use ($actor, $clinic, $input): CrossBorderAccessApproval {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $this->ensureOpen($clinic);

            $approval = new CrossBorderAccessApproval;
            $approval->clinic_id = $clinic->id;
            $approval->source_country_code = $input['source_country_code'];
            $approval->destination_country_code = $input['destination_country_code'];
            $approval->purpose = $input['purpose'];
            $approval->legal_basis_ref = $input['legal_basis_ref'];
            $approval->approval_status = 'pending';
            $approval->requested_by = $actor->id;
            $approval->valid_from = CarbonImmutable::createFromFormat('!'.self::LOCAL_FORMAT, $input['valid_from'], 'UTC');
            $approval->valid_to = CarbonImmutable::createFromFormat('!'.self::LOCAL_FORMAT, $input['valid_to'], 'UTC');
            if (! $approval->valid_to->greaterThan($approval->valid_from)) {
                throw ValidationException::withMessages(['valid_to' => __('The end must be later than the start.')]);
            }
            if (! $approval->valid_to->greaterThan(now())) {
                throw ValidationException::withMessages(['valid_to' => __('This validity window has already ended.')]);
            }
            $this->persist($approval, $actor, 'submitted');

            return $approval;
        });
    }

    /** pending → approved or denied; approved → revoked. Denied and revoked are final. */
    public function decide(User $actor, Clinic $clinic, int $id, string $decision): void
    {
        Gate::forUser($actor)->authorize(Permission::DECIDE_CROSS_BORDER_APPROVALS);
        $event = self::EVENTS[$decision] ?? throw ValidationException::withMessages(['decision' => __('Choose a review decision.')]);

        DB::transaction(function () use ($actor, $clinic, $id, $decision, $event): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $approval = CrossBorderAccessApproval::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);

            $from = $decision === 'revoked' ? 'approved' : 'pending';
            if ($approval->approval_status !== $from) {
                throw ValidationException::withMessages(['decision' => __('This request changed. Refresh it before deciding.')]);
            }
            if ((int) $approval->requested_by === $actor->id) {
                throw ValidationException::withMessages(['decision' => __('Someone other than the submitter must decide this request.')]);
            }
            if ($decision === 'approved') {
                $this->ensureOpen($clinic);
                $this->ensureApprovable($approval);
                $approval->approved_by = $actor->id;
            }

            $approval->approval_status = $decision;
            $this->persist($approval, $actor, $event);
        });
    }

    private function ensureOpen(Clinic $clinic): void
    {
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['decision' => __('A closed clinic cannot be changed.')]);
        }
    }

    private function ensureApprovable(CrossBorderAccessApproval $approval): void
    {
        if (! $approval->valid_to->greaterThan(now())) {
            throw ValidationException::withMessages(['decision' => __('This validity window has already ended.')]);
        }

        $overlaps = CrossBorderAccessApproval::query()
            ->where($approval->only(['clinic_id', 'source_country_code', 'destination_country_code']))
            ->where('approval_status', 'approved')
            ->where('valid_from', '<', UserBranchMembership::stamp($approval->valid_to))
            ->where('valid_to', '>', UserBranchMembership::stamp($approval->valid_from))
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['decision' => __('An approved window for this route already covers part of this period.')]);
        }
    }

    private function persist(CrossBorderAccessApproval $approval, User $actor, string $event): void
    {
        if (! $approval->save()) {
            throw new RuntimeException('The cross-border approval write was cancelled.');
        }

        $this->audit->record('clinic.cross_border_'.$event, 'cross_border_approval', $approval->id, $actor,
            clinicId: $approval->clinic_id);
    }
}
