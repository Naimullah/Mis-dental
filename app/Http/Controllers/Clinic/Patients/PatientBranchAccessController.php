<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\RevokePatientBranchAccessRequest;
use App\Http\Requests\Patients\StorePatientBranchAccessRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\PatientBranchAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientBranchAccessController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, int $patient, PatientBranchAccessPolicy $policy): Response
    {
        $record = $this->homePatient($clinic, $branch, $patient);
        $actor = $request->user();
        abort_unless($policy->viewAny($actor, $branch), 403);
        $filters = $request->validate([
            'q' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(['active', 'expired', 'revoked'])],
            'sort' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $branches = ClinicBranch::query()->where('clinic_id', $clinic->id)
            ->whereExists(fn ($memberships) => $memberships->selectRaw('1')->from('user_branch_memberships')
                ->whereColumn('user_branch_memberships.clinic_id', 'clinic_branches.clinic_id')
                ->whereColumn('user_branch_memberships.branch_id', 'clinic_branches.id')
                ->where('user_id', $actor->id)->where('status', 'active'))
            ->orderBy('name')->orderBy('id')->get();
        $visible = $branches->filter(fn (ClinicBranch $destination) => $policy->viewAny($actor, $destination))->keyBy('id');
        $destinations = $branches->filter(fn (ClinicBranch $destination) => $destination->id !== $branch->id
            && $policy->create($actor, $branch, $destination, $patient));
        $now = now('UTC')->toDateTimeString();
        $status = "CASE WHEN grant_status = 'active' AND expires_at <= ? THEN 'expired' ELSE grant_status END";
        $grants = PatientBranchAccess::query()->where('clinic_id', $clinic->id)->where('patient_id', $record->id)
            ->whereIn('branch_id', $visible->keys())
            ->when(isset($filters['q']), fn (Builder $query) => $query->whereKey($filters['q']))
            ->when(isset($filters['status']), fn (Builder $query) => $query->whereRaw("($status) = ?", [$now, $filters['status']]))
            ->orderBy('granted_at', $filters['sort'] ?? 'desc')->orderBy('id', $filters['sort'] ?? 'desc')
            ->paginate(20)->appends($filters);
        $rows = $grants->getCollection()->map(fn (PatientBranchAccess $grant) => [
            'id' => $grant->id,
            'branch_id' => $grant->branch_id,
            'branch' => $visible[$grant->branch_id]->name,
            'basis' => $grant->grant_basis,
            'purpose' => $grant->purpose,
            'status' => $grant->grant_status === 'active' && $grant->expires_at !== null && $grant->expires_at->toDateTimeString() <= $now
                ? 'expired' : $grant->grant_status,
            'grantedBy' => $grant->granted_by,
            'grantedAt' => $grant->granted_at->toIso8601String(),
            'expiresAt' => $grant->expires_at?->toIso8601String(),
            'revokedBy' => $grant->revoked_by,
            'revokedAt' => $grant->revoked_at?->toIso8601String(),
            'canRevoke' => $policy->revoke($actor, $branch, $grant),
        ]);

        Inertia::encryptHistory();

        return Inertia::render('clinic/patients/branch-access', [
            'base' => route('clinic.patient-branch-access.index', [$clinic, $branch, $patient], false),
            'profile' => route('clinic.patients.show', [$clinic, $branch, $patient], false),
            'patientId' => $patient,
            'destinations' => $destinations->values()->map->only(['id', 'name']),
            'canRevokeById' => $policy->revokeFromBranch($actor, $branch),
            'purposes' => collect(PatientBranchAccess::PURPOSES_BY_BASIS)->except('registration'),
            'filters' => $filters,
            'grants' => [
                'data' => $rows,
                'prev_page_url' => $grants->previousPageUrl(),
                'next_page_url' => $grants->nextPageUrl(),
            ],
        ]);
    }

    public function store(StorePatientBranchAccessRequest $request, Clinic $clinic, ClinicBranch $branch, int $patient, PatientBranchAccessService $service): RedirectResponse
    {
        $this->homePatient($clinic, $branch, $patient);
        $data = $request->validated();
        $service->grant($clinic->id, $branch->id, $patient, (int) $data['branch_id'], $request->safe()->only(['grant_basis', 'purpose', 'expires_at']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch access granted.')]);

        $route = $request->user()->can(PatientBranchAccessService::VIEW, [$branch])
            ? 'clinic.patient-branch-access.index' : 'clinic.patients.show';

        return to_route($route, [$clinic, $branch, $patient], 303);
    }

    public function revoke(RevokePatientBranchAccessRequest $request, Clinic $clinic, ClinicBranch $branch, int $patient, int $grant, PatientBranchAccessService $service): RedirectResponse
    {
        $this->homePatient($clinic, $branch, $patient);
        $service->revoke($clinic->id, $branch->id, $grant, $patient);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch access revoked.')]);

        $route = $request->user()->can(PatientBranchAccessService::VIEW, [$branch])
            ? 'clinic.patient-branch-access.index' : 'clinic.patients.show';

        return to_route($route, [$clinic, $branch, $patient], 303);
    }

    private function homePatient(Clinic $clinic, ClinicBranch $branch, int $patient): Patient
    {
        return Patient::query()->where('clinic_id', $clinic->id)
            ->where('registered_at_branch_id', $branch->id)->findOrFail($patient, ['id']);
    }
}
