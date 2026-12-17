<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicLicenseStatus as Status;
use App\Enums\ClinicStatus;
use App\Enums\LicenseAppliesTo;
use App\Models\Branches\BranchLicense;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\LicenseTypes\LicenseType;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BranchLicenseService
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, ?int $id, array $data): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_LICENSES);

        try {
            DB::transaction(function () use ($actor, $clinic, $branch, $id, $data): void {
                $branch = $this->lockBranch($clinic, $branch);
                $license = $id === null ? $branch->licenses()->make() : $this->pendingLicense($branch, $id);
                if ($id === null) {
                    $type = $branch->country_iso2 === null ? null : LicenseType::query()
                        ->selectable($branch->country_iso2, LicenseAppliesTo::Facility)->lockForUpdate()->find($data['license_type_id']);
                    if ($type === null) {
                        throw ValidationException::withMessages(['license_type_id' => __('Choose an active facility license type for the branch country.')]);
                    }
                    $license->clinic_id = $clinic->id;
                    $license->license_type_id = $type->id;
                }
                $license->fill([
                    'license_number' => $data['license_number'],
                    'issuing_authority' => $data['issuing_authority'],
                    'issued_on' => $data['issued_on'],
                    'expires_on' => $data['expires_on'] ?? null,
                ]);
                if ($id !== null && ! $license->isDirty()) {
                    return;
                }
                $this->write($actor, $license, $id === null ? 'created' : 'updated');
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['license_number' => __('This license number is already recorded for this type and issuing authority.')]);
        }
    }

    public function decide(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, Status $decision): void
    {
        Gate::forUser($actor)->authorize(Permission::VERIFY_BRANCH_LICENSES);

        DB::transaction(function () use ($actor, $clinic, $branch, $id, $decision): void {
            $license = $this->pendingLicense($this->lockBranch($clinic, $branch), $id);
            if ($decision === Status::Pending) {
                throw ValidationException::withMessages(['verification_status' => __('Invalid license decision.')]);
            }
            if ($decision === Status::Verified && $license->expires_on !== null && $license->expires_on < today()->toDateString()) {
                throw ValidationException::withMessages(['verification_status' => __('An expired license cannot be verified.')]);
            }
            $license->verification_status = $decision;
            $this->write($actor, $license, $decision->value);
        });
    }

    private function lockBranch(Clinic $clinic, ClinicBranch $branch): ClinicBranch
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
        }

        return $branch;
    }

    private function pendingLicense(ClinicBranch $branch, int $id): BranchLicense
    {
        $license = $branch->licenses()->lockForUpdate()->findOrFail($id);
        if ($license->verification_status !== Status::Pending) {
            throw ValidationException::withMessages(['verification_status' => __('Only a pending license can be changed.')]);
        }

        return $license;
    }

    private function write(User $actor, BranchLicense $license, string $action): void
    {
        if (! $license->save()) {
            throw new RuntimeException('The branch license write was cancelled.');
        }
        $this->audit->record('branch.license_'.$action, 'branch_license', $license->id, $actor, clinicId: $license->clinic_id);
    }
}
