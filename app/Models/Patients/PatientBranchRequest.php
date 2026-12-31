<?php

namespace App\Models\Patients;

use App\Enums\PatientBranchRequestPurpose;
use App\Enums\PatientBranchRequestStatus;
use App\Enums\PatientBranchRequestType;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientBranchRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Table 190. Written only by PatientBranchRequestService. `reason` is sensitive: never log it.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $patient_id
 * @property int $source_branch_id
 * @property int $destination_branch_id
 * @property PatientBranchRequestType $request_type
 * @property PatientBranchRequestPurpose $purpose
 * @property string|null $reason
 * @property PatientBranchRequestStatus $status
 * @property int $requested_by
 * @property CarbonImmutable $requested_at
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $expires_at
 * @property int|null $accepted_access_grant_id
 * @property int|null $cross_border_approval_id
 * @property int $version
 */
final class PatientBranchRequest extends Model
{
    /** @use HasFactory<PatientBranchRequestFactory> */
    use HasFactory;

    protected $guarded = ['*'];

    protected $hidden = ['reason'];

    protected $dateFormat = 'Y-m-d H:i:s';

    protected function casts(): array
    {
        return [
            'clinic_id' => 'integer',
            'patient_id' => 'integer',
            'source_branch_id' => 'integer',
            'destination_branch_id' => 'integer',
            'request_type' => PatientBranchRequestType::class,
            'purpose' => PatientBranchRequestPurpose::class,
            'status' => PatientBranchRequestStatus::class,
            'requested_by' => 'integer',
            'requested_at' => 'immutable_datetime',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'accepted_access_grant_id' => 'integer',
            'cross_border_approval_id' => 'integer',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        self::deleting(function (): void {
            throw new LogicException('Patient branch request history is retained.');
        });
    }
}
