<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Enums\BranchStatus;
use App\Enums\PatientBranchRequestPurpose;
use App\Enums\PatientBranchRequestStatus;
use App\Enums\PatientBranchRequestType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientBranchRequestRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicSetting;
use App\Models\Patients\PatientBranchRequest;
use App\Policies\PatientBranchRequestPolicy;
use App\Policies\PatientBranchRequestEventPolicy;
use App\Services\Patients\PatientBranchRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientBranchRequestController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, PatientBranchRequestPolicy $policy, PatientBranchRequestService $service): Response
    {
        $actor = $request->user();
        $can = $policy->abilities($actor, $branch);
        abort_unless($can['view'], 403);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::enum(PatientBranchRequestStatus::class)],
            'request_type' => ['nullable', Rule::enum(PatientBranchRequestType::class)],
            'direction' => ['nullable', Rule::in(['incoming', 'outgoing'])],
            'sort' => ['nullable', Rule::in(['requested_at', 'status', 'expires_at'])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in([10, 20, 50])],
        ]);
        $service->expireDue($actor, $branch);

        $sort = $filters['sort'] ?? 'requested_at';
        $dir = $filters['dir'] ?? 'desc';
        $page = $service->visible($branch)
            ->join('patients', fn ($join) => $join->on('patients.id', '=', 'patient_branch_requests.patient_id')
                ->on('patients.clinic_id', '=', 'patient_branch_requests.clinic_id'))
            ->select('patient_branch_requests.*', 'patients.patient_no', 'patients.first_name', 'patients.last_name')
            ->when(isset($filters['q']), fn (Builder $query) => $query->where('patients.patient_no', 'like', '%'.addcslashes($filters['q'], '%_\\').'%'))
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('patient_branch_requests.status', $filters['status']))
            ->when(isset($filters['request_type']), fn (Builder $query) => $query->where('request_type', $filters['request_type']))
            ->when(isset($filters['direction']), fn (Builder $query) => $query->where(
                $filters['direction'] === 'incoming' ? 'destination_branch_id' : 'source_branch_id', $branch->id))
            ->orderBy('patient_branch_requests.'.$sort, $dir)->orderBy('patient_branch_requests.id', $dir)
            ->paginate((int) ($filters['per_page'] ?? 20))->appends($filters);

        $branches = ClinicBranch::query()->where('clinic_id', $clinic->id)->orderBy('name')->orderBy('id')->get();
        $names = $branches->pluck('name', 'id');
        $users = DB::table('users')->whereIn('id', $page->getCollection()->flatMap(fn (PatientBranchRequest $row) => [$row->requested_by, $row->reviewed_by])->filter()->unique())
            ->pluck('name', 'id');
        $time = fn ($value): ?string => $value?->format('Y-m-d H:i');

        Inertia::encryptHistory();

        return Inertia::render('clinic/patients/branch-requests', [
            'base' => route('clinic.patient-branch-requests.index', [$clinic, $branch], false),
            'branchName' => $branch->name,
            'requests' => [
                'data' => $page->getCollection()->map(fn (PatientBranchRequest $row) => [
                    'id' => $row->id,
                    'patient_no' => $row->getAttribute('patient_no'),
                    'patient_name' => trim($row->getAttribute('first_name').' '.$row->getAttribute('last_name')),
                    'source' => $names[$row->source_branch_id] ?? '',
                    'destination' => $names[$row->destination_branch_id] ?? '',
                    'destination_branch_id' => $row->destination_branch_id,
                    'incoming' => $row->destination_branch_id === $branch->id,
                    'request_type' => $row->request_type->value,
                    'purpose' => $row->purpose->value,
                    'reason' => $can['sensitive'] ? $row->reason : null,
                    'status' => $row->status->value,
                    'requested_by' => $users[$row->requested_by] ?? '',
                    'reviewed_by' => $row->reviewed_by === null ? null : ($users[$row->reviewed_by] ?? ''),
                    'requested_at' => $time($row->requested_at),
                    'expires_at' => $time($row->expires_at),
                    'version' => $row->version,
                    'actions' => $service->actions($row, $branch, $can),
                ])->values(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
            'filters' => $filters,
            'destinations' => $branches->filter(fn (ClinicBranch $other) => $other->id !== $branch->id
                && $other->status === BranchStatus::Active && $other->country_iso2 === $branch->country_iso2)
                ->values()->map->only(['id', 'name']),
            'types' => array_column(PatientBranchRequestType::cases(), 'value'),
            'purposes' => array_column(PatientBranchRequestPurpose::cases(), 'value'),
            'statuses' => array_column(PatientBranchRequestStatus::cases(), 'value'),
            'canCreate' => $can['create'] && $branch->status === BranchStatus::Active,
            'canSeeReason' => $can['sensitive'],
            'canViewEvents' => app(PatientBranchRequestEventPolicy::class)->view($actor, $branch),
            'sharingEnabled' => ClinicSetting::query()->where('clinic_id', $clinic->id)->where('cross_branch_patient_access_enabled', true)->exists(),
        ]);
    }

    public function store(PatientBranchRequestRequest $request, Clinic $clinic, ClinicBranch $branch, PatientBranchRequestService $service): RedirectResponse
    {
        $service->create($request->user(), $branch, $request->validated());

        return $this->done($clinic, $branch, __('Draft saved.'));
    }

    public function update(PatientBranchRequestRequest $request, Clinic $clinic, ClinicBranch $branch, int $branchRequest, PatientBranchRequestService $service): RedirectResponse
    {
        $service->update($request->user(), $branch, $branchRequest, $request->validated());

        return $this->done($clinic, $branch, __('Draft saved.'));
    }

    public function act(PatientBranchRequestRequest $request, Clinic $clinic, ClinicBranch $branch, int $branchRequest, string $action, PatientBranchRequestService $service): RedirectResponse
    {
        $service->act($request->user(), $branch, $branchRequest, $action, (int) $request->validated('version'));

        return $this->done($clinic, $branch, __('Request updated.'));
    }

    private function done(Clinic $clinic, ClinicBranch $branch, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('clinic.patient-branch-requests.index', [$clinic, $branch], 303);
    }
}
