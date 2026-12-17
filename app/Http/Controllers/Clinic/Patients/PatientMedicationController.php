<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Enums\PatientStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientMedicationRequest;
use App\Http\Requests\Patients\StopPatientMedicationRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Patients\PatientMedicationList;
use App\Services\Patients\PatientMedicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientMedicationController extends Controller
{
    public function __construct(
        private readonly PatientMedicationService $medications,
        private readonly PatientMedicationList $list,
        private readonly BranchMembershipAccess $access,
    ) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $patient): JsonResponse|Response
    {
        if (! $request->expectsJson()) {
            return $this->workflow($request, $branch, $patient);
        }

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => ['nullable', Rule::in(['active', 'stopped', 'entered_in_error'])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->medications->visible($request->user(), $branch, $patient);
        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(medication_name LIKE ? ESCAPE '!' OR dose_text LIKE ? ESCAPE '!' OR frequency_text LIKE ? ESCAPE '!')", [$like, $like, $like]);
        }
        $page = $query->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'stopped' THEN 1 ELSE 2 END")
            ->orderBy('medication_name')->orderBy('id')->paginate(25)->appends($filters);
        $page->getCollection()->each->makeVisible(['medication_name', 'dose_text', 'frequency_text']);

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    /** The workflow page: patient header, filtered list and the actions this user may take. */
    private function workflow(Request $request, ClinicBranch $branch, int $patientId): Response
    {
        $record = $this->medications->patient($request->user(), $branch, $patientId);
        $permissions = $this->access->permissions($request->user(), $branch);
        $mutable = in_array($record->status, [PatientStatus::Active, PatientStatus::Inactive], true);
        $base = route('clinic.patients.index', [$branch->clinic_id, $branch->getKey()], false);

        return Inertia::render('clinic/patients/medications', [
            ...$this->list->page($request, $branch, $patientId),
            'patient' => [
                'id' => $record->getKey(),
                'patient_no' => $record->getAttribute('patient_no'),
                'name' => trim($record->first_name.' '.$record->last_name),
            ],
            'path' => "{$base}/{$patientId}",
            'canCreate' => $mutable && in_array(Permission::CREATE_PATIENT_MEDICATIONS, $permissions, true),
            'canUpdate' => $mutable && in_array(Permission::UPDATE_PATIENT_MEDICATIONS, $permissions, true),
        ]);
    }

    public function store(PatientMedicationRequest $request, string $clinic, ClinicBranch $branch, int $patient): RedirectResponse
    {
        $this->medications->create($request->user(), $branch, $patient, $request->validated());

        return back(303);
    }

    public function update(PatientMedicationRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $medication): RedirectResponse
    {
        $this->medications->update($request->user(), $branch, $patient, $medication, $request->validated());

        return back(303);
    }

    public function stop(StopPatientMedicationRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $medication): RedirectResponse
    {
        $this->medications->stop($request->user(), $branch, $patient, $medication, $request->validated('ended_on'));

        return back(303);
    }

    public function resume(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $medication): RedirectResponse
    {
        $this->medications->resume($request->user(), $branch, $patient, $medication);

        return back(303);
    }

    public function markEnteredInError(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $medication): RedirectResponse
    {
        $this->medications->markEnteredInError($request->user(), $branch, $patient, $medication);

        return back(303);
    }
}
