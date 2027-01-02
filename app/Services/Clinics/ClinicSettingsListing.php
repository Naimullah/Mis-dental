<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Teeth\ToothNumberingSystem;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The platform list of clinic settings: the clinic list (search, status, sort, paging) with each clinic's settings
 * beside it and two more filters, the default numbering system and whether patient sharing between branches is on.
 * Read only; a clinic has exactly one settings row, so the join never repeats a clinic.
 */
class ClinicSettingsListing
{
    public function __construct(private readonly ClinicQuery $clinics) {}

    /** @return array{q: string, status: string, facility_type: string, ownership_type: string, sort: string, dir: string, per_page: int, numbering: string, sharing: string} */
    public function filters(Request $request): array
    {
        $numbering = $request->query('numbering');
        $sharing = $request->query('sharing');

        return [
            ...$this->clinics->filters($request),
            'numbering' => is_string($numbering) && ToothNumberingSystem::query()->whereKey($numbering)->exists() ? $numbering : 'all',
            'sharing' => in_array($sharing, ['on', 'off'], true) ? $sharing : 'all',
        ];
    }

    /**
     * @param  array{q: string, status: string, facility_type: string, ownership_type: string, sort: string, dir: string, per_page: int, numbering: string, sharing: string}  $filters
     * @return LengthAwarePaginator<int, array{id: int, code: string, name: string, status: ClinicStatus, default_dental_numbering_code: mixed, cross_branch_patient_access_enabled: bool, patient_portal_enabled: bool, online_booking_enabled: bool}>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->clinics->build($filters)
            ->join('clinic_settings', 'clinic_settings.clinic_id', '=', 'clinics.id');
        if ($filters['numbering'] !== 'all') {
            $query->where('clinic_settings.default_dental_numbering_code', $filters['numbering']);
        }
        if ($filters['sharing'] !== 'all') {
            $query->where('clinic_settings.cross_branch_patient_access_enabled', $filters['sharing'] === 'on');
        }

        return $query->paginate($filters['per_page'], [
            'clinics.id', 'clinics.code', 'clinics.name', 'clinics.status',
            'clinic_settings.default_dental_numbering_code', 'clinic_settings.cross_branch_patient_access_enabled',
            'clinic_settings.patient_portal_enabled', 'clinic_settings.online_booking_enabled',
        ])->through(fn (Clinic $clinic): array => [
            'id' => $clinic->id, 'code' => $clinic->code, 'name' => $clinic->name, 'status' => $clinic->status,
            'default_dental_numbering_code' => $clinic->getAttribute('default_dental_numbering_code'),
            'cross_branch_patient_access_enabled' => (bool) $clinic->getAttribute('cross_branch_patient_access_enabled'),
            'patient_portal_enabled' => (bool) $clinic->getAttribute('patient_portal_enabled'),
            'online_booking_enabled' => (bool) $clinic->getAttribute('online_booking_enabled'),
        ])->appends($filters);
    }
}
