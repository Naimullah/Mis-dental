<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientToothEventRequest;
use App\Models\Branches\ClinicBranch;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientToothEventPolicy;
use App\Services\Patients\PatientAccessJournal;
use App\Services\Patients\PatientToothEventService;
use App\Services\Patients\PatientToothHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class PatientToothEventController extends Controller
{
    public function index(
        Request $request, string $clinic, ClinicBranch $branch, int $patient,
        PatientToothEventPolicy $policy, PatientBranchAccessPolicy $patients,
        PatientAccessJournal $journal, PatientToothHistory $history,
    ): Response {
        abort_unless($policy->view($request->user(), $branch), 403);
        $person = $patients->clinicalPatients($branch)->findOrFail($patient, ['patients.id', 'patients.patient_no']);
        $filters = $request->validate([
            'q' => 'nullable|string|max:40',
            'source' => 'nullable|in:examination,procedure',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'sort' => 'nullable|in:newest,oldest',
            'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        try {
            $journal->record($branch->clinic_id, $branch->id, $patient, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);
        } catch (Throwable) {
            abort(503);
        }

        Inertia::encryptHistory();

        return Inertia::render('clinic/patients/tooth-events', [
            'patientNo' => $person->getAttribute('patient_no'),
            'profile' => route('clinic.patients.show', [$clinic, $branch, $patient], false),
            'path' => route('clinic.patients.tooth-events.index', [$clinic, $branch, $patient], false),
            'filters' => $filters,
            ...$history->read($branch, $patient, $filters),
        ]);
    }

    public function store(
        PatientToothEventRequest $request, string $clinic, ClinicBranch $branch, int $patient,
        PatientToothEventService $events,
    ): JsonResponse {
        $id = $events->append($request->user(), $branch, $patient, $request->validated());

        return response()->json(['id' => $id], 201);
    }
}
