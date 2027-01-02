<?php

namespace App\Http\Controllers\Clinic\Prescriptions;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Enums\PrescriptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Prescriptions\PrescriptionRequest;
use App\Models\Branches\ClinicBranch;
use App\Policies\PrescriptionPolicy;
use App\Services\Patients\PatientAccessJournal;
use App\Services\Prescriptions\PrescriptionDirectory;
use App\Services\Prescriptions\PrescriptionEvidence;
use App\Services\Prescriptions\PrescriptionSafety;
use App\Services\Prescriptions\PrescriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class PrescriptionController extends Controller
{
    public function __construct(
        private readonly PrescriptionPolicy $policy,
        private readonly PrescriptionService $service,
        private readonly PrescriptionDirectory $directory,
    ) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, PrescriptionEvidence $evidence): Response|JsonResponse
    {
        $actor = $request->user();
        $can = $this->policy->authorize($actor, $branch, 'view');
        $filters = $request->validate([
            'q' => 'nullable|string|max:40', 'status' => ['nullable', Rule::enum(PrescriptionStatus::class)],
            'sort' => 'nullable|in:newest,oldest,number', 'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        $query = $this->service->visible($actor, $branch)
            ->joinSub($this->directory->patients($branch), 'p', 'p.id', '=', 'prescriptions.patient_id')
            ->select(['prescriptions.id', 'prescription_no', 'patient_id', 'p.patient_no', 'dentist_id', 'prescribed_at', 'prescriptions.status']);
        if (($filters['q'] ?? '') !== '') {
            $query->where(fn ($q) => $q->whereRaw('instr(lower(prescription_no),lower(?)) > 0', [$filters['q']])
                ->orWhereRaw('instr(lower(p.patient_no),lower(?)) > 0', [$filters['q']]));
        }
        if (! empty($filters['status'])) {
            $query->where('prescriptions.status', $filters['status']);
        }
        $sort = $filters['sort'] ?? 'newest';
        $page = $query->orderBy($sort === 'number' ? 'prescription_no' : 'prescribed_at', $sort === 'newest' ? 'desc' : 'asc')
            ->orderBy('prescriptions.id', $sort === 'oldest' ? 'asc' : 'desc')->paginate(10)->appends($filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page);
        }
        Inertia::encryptHistory();

        return Inertia::render('clinic/prescriptions/index', [
            'base' => route('clinic.prescriptions.index', [$clinic, $branch], false),
            'medicineLookup' => $can['medicines'] ? route('clinic.medicines.lookup', [$clinic, $branch], false) : null,
            'branchName' => $branch->name, 'prescriptions' => $page, 'filters' => $filters, 'can' => $can,
            'evidenceAvailable' => $evidence->available(),
            'dentists' => $this->directory->dentists($branch, now()->utc()->toDateTimeString())
                ->distinct()->orderBy('e.last_name')->get(['d.id', 'e.first_name', 'e.last_name']),
            'languages' => DB::table('locales')->where('is_active', true)->orderBy('code')->pluck('code'),
        ]);
    }

    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $can = $this->policy->authorize($request->user(), $branch, 'detail');
        abort_unless($can['create'] || $can['update'], 403);
        $input = $request->validate(['q' => 'nullable|string|max:40', 'patient_id' => 'sometimes|integer|min:1',
            'dentist_id' => 'required_with:patient_id|integer|min:1']);
        $patients = $this->directory->patients($branch)->whereNotIn('patients.status', ['merged', 'deceased']);
        if (! isset($input['patient_id'])) {
            abort_unless($can['create'], 403);

            return response()->json($patients->select('patients.id', 'patients.patient_no')
                ->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$input['q'] ?? ''])->orderBy('patient_no')->limit(30)->get());
        }
        $patient = (int) $input['patient_id'];
        $dentist = (int) $input['dentist_id'];
        abort_unless($patients->where('patients.id', $patient)->exists()
            && $this->directory->dentists($branch, now()->utc()->toDateTimeString())->where('d.id', $dentist)->exists(), 404);
        $result = [];
        foreach (['examination' => 'examined_at', 'session' => 'started_at'] as $kind => $time) {
            if ($can[$kind]) {
                $result[$kind] = $this->directory->sources($branch, $patient, $dentist, $kind)
                    ->orderByDesc('id')->get(['id', $time.' as time', 'status']);
            }
        }

        return response()->json($result);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $prescription,
        PatientAccessJournal $journal, PrescriptionSafety $safety): JsonResponse
    {
        $actor = $request->user();
        $can = $this->policy->authorize($actor, $branch, 'detail');
        $row = $this->service->visible($actor, $branch)->findOrFail($prescription);
        try {
            $journal->record($branch->clinic_id, $branch->id, $row->patient_id, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);
        } catch (Throwable) {
            abort(503);
        }
        $own = $this->policy->isPrescriber($actor, $branch, $row->dentist_id);
        $linked = (! $row->examination_id || $can['examination']) && (! $row->session_id || $can['session']);

        return response()->json([
            ...$row->only(['id', 'status', 'patient_id', 'dentist_id', 'prescription_no', 'prescribed_at',
                'notes', 'authored_locale_code', 'signed_at', 'signed_by']),
            'examination_id' => $can['examination'] ? $row->examination_id : null,
            'session_id' => $can['session'] ? $row->session_id : null,
            'version' => $safety->version($row),
            'editable' => $linked && $can['update'] && $row->status === PrescriptionStatus::Draft,
            'prescriber' => $own, 'canSign' => $linked && $own && $can['sign'],
            'readyToSign' => $row->status === PrescriptionStatus::Draft && $linked && $own && $can['sign']
                && $safety->ready($row, $actor->id),
        ]);
    }

    public function write(PrescriptionRequest $request, string $clinic, ClinicBranch $branch, ?int $prescription = null): JsonResponse
    {
        $result = $this->service->perform($request->user(), $branch, $request->action(), $prescription, $request->validated());

        return response()->json($result, $request->action() === 'create' ? 201 : 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
