<?php

namespace App\Services;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PatientBranchAccessService
{
    // Gates delegate to PatientBranchAccessPolicy; catalog approval is a separate prerequisite.
    public const VIEW = 'patient-branch-grants.view';

    public const GRANT = 'patient-branch-grants.grant';

    public const REVOKE = 'patient-branch-grants.revoke';

    public function __construct(
        private readonly BranchMembershipAccess $membership,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * Each explicit call creates a new grant, including a regrant. No historical row is reactivated.
     *
     * @param  array<string, mixed>  $attributes  Basis, purpose and canonical UTC expiry from validation.
     */
    public function grant(int $clinicId, int $operatingBranchId, int $patientId, int $branchId, array $attributes): PatientBranchAccess
    {
        try {
            return $this->write(function () use ($clinicId, $operatingBranchId, $patientId, $branchId, $attributes): PatientBranchAccess {
                [$actor, $operating] = $this->context($clinicId, $operatingBranchId, self::GRANT);
                $destination = $this->branch($clinicId, $branchId);
                abort_unless($this->membership->allows($actor, $destination), 403);
                $this->authorize($actor, self::GRANT, [$operating, $destination, $patientId]);
                Patient::query()->where('clinic_id', $clinicId)->findOrFail($patientId, ['id']);

                $now = $this->now();
                [$basis, $purpose, $expiry] = $this->issuance($attributes, $now);
                $current = $this->scope($clinicId, $patientId, $branchId)->where('grant_status', 'active')->first();
                if ($current !== null) {
                    if ($current->expires_at === null || $current->expires_at > $now) {
                        throw ValidationException::withMessages(['branch_id' => __('An active grant already exists for this patient and branch.')]);
                    }
                    $this->save($current->forceFill(['grant_status' => 'expired']));
                    $this->record($actor, $current, $operating, 'expired', 'active');
                }

                $grant = (new PatientBranchAccess)->forceFill([
                    'clinic_id' => $clinicId,
                    'patient_id' => $patientId,
                    'branch_id' => $branchId,
                    'grant_basis' => $basis,
                    'purpose' => $purpose,
                    'grant_status' => 'active',
                    'granted_by' => $actor->id,
                    'granted_at' => $now,
                    'expires_at' => $expiry,
                ]);
                $this->save($grant);
                $this->record($actor, $grant, $operating, 'granted');

                return $grant;
            });
        } catch (QueryException $exception) {
            $message = $exception->getMessage();
            $duplicate = str_contains($message, 'UNIQUE constraint failed: patient_branch_access.clinic_id, patient_branch_access.patient_id, patient_branch_access.branch_id')
                || (str_contains($message, 'Invalid or duplicate patient branch grant')
                    && $this->scope($clinicId, $patientId, $branchId)->where('grant_status', 'active')->exists());
            if ($duplicate) {
                throw ValidationException::withMessages(['branch_id' => __('An active grant already exists for this patient and branch.')]);
            }

            throw $exception;
        }
    }

    public function retrieve(int $clinicId, int $operatingBranchId, int $grantId): PatientBranchAccess
    {
        [$actor, $branch] = $this->context($clinicId, $operatingBranchId, self::VIEW);
        $this->authorize($actor, self::VIEW, [$branch]);

        return PatientBranchAccess::query()->where('clinic_id', $clinicId)->where('branch_id', $operatingBranchId)->findOrFail($grantId);
    }

    public function revoke(int $clinicId, int $operatingBranchId, int $grantId, ?int $patientId = null): PatientBranchAccess
    {
        return $this->write(function () use ($clinicId, $operatingBranchId, $grantId, $patientId): PatientBranchAccess {
            [$actor, $operating] = $this->context($clinicId, $operatingBranchId, self::REVOKE);
            $grant = PatientBranchAccess::query()->where('clinic_id', $clinicId)
                ->when($patientId !== null, fn (Builder $query) => $query->where('patient_id', $patientId))->find($grantId);
            // The destination may be closed. Authority comes from the operating/home branch.
            $this->authorize($actor, self::REVOKE, [$operating, $grant]);
            abort_if($grant === null, 403);
            if ($grant->grant_status !== 'active') {
                throw ValidationException::withMessages(['grant' => __('Only an active grant can be revoked.')]);
            }

            $now = $this->now();
            if ($grant->granted_at > $now) {
                throw ValidationException::withMessages(['grant' => __('The selected grant is unavailable.')]);
            }
            $this->save($grant->forceFill(['grant_status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => $now]));
            $this->record($actor, $grant, $operating, 'revoked', 'active');

            return $grant;
        });
    }

    /**
     * Ends a grant that a branch request (table 190) issued, when that request is completed or cancelled. The caller
     * has authorized the request action and holds the transaction; no separate revoke permission is needed.
     */
    public function endForRequest(User $actor, PatientBranchAccess $grant, ClinicBranch $operating): void
    {
        $this->save($grant->forceFill(['grant_status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => $this->now()]));
        $this->record($actor, $grant, $operating, 'revoked', 'active');
    }

    /**
     * Grant validity only. The caller must separately enforce clinical access policy and settings.
     */
    public function hasActiveGrant(int $clinicId, int $patientId, int $branchId): bool
    {
        return $this->scope($clinicId, $patientId, $branchId)->effective()->exists();
    }

    public function update(): never
    {
        throw ValidationException::withMessages(['request' => __('Patient branch grants cannot be edited.')]);
    }

    /** @return array{User, ClinicBranch} */
    private function context(int $clinicId, int $operatingBranchId, string $ability): array
    {
        $sessionActor = Auth::user();
        abort_unless(Gate::has($ability) && $sessionActor instanceof User && $sessionActor->exists, 403);
        $actor = User::query()->where('scope', 'clinic')->where('is_active', true)->whereKey($sessionActor->getKey())->first();
        abort_if($actor === null, 403);
        $branch = $this->branch($clinicId, $operatingBranchId);
        abort_unless($this->membership->allows($actor, $branch), 403);

        return [$actor, $branch];
    }

    /** @param list<mixed> $arguments */
    private function authorize(User $actor, string $ability, array $arguments): void
    {
        Gate::forUser($actor)->authorize($ability, $arguments);
    }

    private function branch(int $clinicId, int $branchId): ClinicBranch
    {
        return ClinicBranch::query()->where('clinic_id', $clinicId)->findOrFail($branchId);
    }

    /** @return Builder<PatientBranchAccess> */
    private function scope(int $clinicId, int $patientId, int $branchId): Builder
    {
        return PatientBranchAccess::query()->where(['clinic_id' => $clinicId, 'patient_id' => $patientId, 'branch_id' => $branchId]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{string, string, string}
     */
    private function issuance(array $attributes, CarbonImmutable $now): array
    {
        if (array_diff_key($attributes, array_flip(['grant_basis', 'purpose', 'expires_at'])) !== []) {
            throw ValidationException::withMessages(['request' => __('This field cannot be submitted for this grant operation.')]);
        }
        $basis = $attributes['grant_basis'] ?? null;
        $purpose = $attributes['purpose'] ?? null;
        // Registration-only issuance is reserved for separately approved Table 49 integration.
        if (! is_string($basis) || $basis === 'registration' || ! isset(PatientBranchAccess::PURPOSES_BY_BASIS[$basis])) {
            throw ValidationException::withMessages(['grant_basis' => __('validation.in', ['attribute' => __('Grant basis')])]);
        }
        if (! in_array($purpose, PatientBranchAccess::PURPOSES_BY_BASIS[$basis], true)) {
            throw ValidationException::withMessages(['purpose' => __('This purpose is not allowed for the selected grant basis.')]);
        }
        $expiry = $attributes['expires_at'] ?? null;
        if (! is_string($expiry) || ! CarbonImmutable::canBeCreatedFromFormat($expiry, 'Y-m-d H:i:s')
            || CarbonImmutable::parse($expiry, 'UTC')->toDateTimeString() !== $expiry
            || $expiry <= $now->toDateTimeString() || $expiry > $now->addDays(30)->toDateTimeString()) {
            throw ValidationException::withMessages(['expires_at' => __('Grant expiry must be in the future and within 30 days.')]);
        }

        return [$basis, $purpose, $expiry];
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }

    /** @param Closure(): PatientBranchAccess $operation */
    private function write(Closure $operation): PatientBranchAccess
    {
        try {
            return DB::transaction($operation, 3);
        } catch (QueryException $exception) {
            $sqliteCode = ((int) ($exception->errorInfo[1] ?? 0)) & 255;
            if (DB::getDriverName() === 'sqlite' && in_array($sqliteCode, [5, 6], true)) {
                throw ValidationException::withMessages(['grant' => __('The grant could not be saved because another write is in progress. Try again.')]);
            }

            throw $exception;
        }
    }

    private function save(PatientBranchAccess $grant): void
    {
        if (! $grant->save()) {
            throw new RuntimeException('The patient branch grant write was cancelled.');
        }
    }

    private function record(User $actor, PatientBranchAccess $grant, ClinicBranch $operating, string $event, ?string $previous = null): void
    {
        $id = $this->audit->record('patient_branch_access.'.$event, 'patient_branch_access', $grant->id, $actor, clinicId: $grant->clinic_id);
        $this->audit->recordChanges($id, [
            'branch_id' => [null, (string) $grant->branch_id],
            'operating_branch_id' => [null, (string) $operating->id],
            'grant_basis' => [null, $grant->grant_basis],
            'purpose' => [null, $grant->purpose],
            'grant_status' => [$previous, $grant->grant_status],
            'granted_at' => [null, $grant->granted_at->toDateTimeString()],
            'expires_at' => [null, $grant->expires_at?->toDateTimeString()],
            'revoked_at' => [null, $grant->revoked_at?->toDateTimeString()],
        ]);
    }
}
