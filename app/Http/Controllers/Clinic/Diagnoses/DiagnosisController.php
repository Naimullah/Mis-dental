<?php

namespace App\Http\Controllers\Clinic\Diagnoses;

use App\Enums\DiagnosisStatus;
use App\Http\Requests\Diagnoses\DiagnosisRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Examinations\Examination;
use App\Models\Permissions\Permission;
use App\Policies\DiagnosisPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Diagnoses\DiagnosisService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DiagnosisController
{
    public function __construct(private readonly DiagnosisService $service, private readonly BranchMembershipAccess $access,
        private readonly DiagnosisPolicy $policy, private readonly PatientBranchAccessPolicy $patients) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'patient_id' => ['integer', 'min:1'], 'examination_id' => ['integer', 'min:1'], 'dentist_id' => ['integer', 'min:1'],
            'tooth_id' => ['integer', 'min:1'], 'status' => [Rule::enum(DiagnosisStatus::class)], 'q' => ['nullable', 'string', 'max:100'],
            'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
            'sort' => [Rule::in(['created_at', 'status', 'dentist_id', 'tooth_id'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $query = $this->service->visible($request->user(), $branch);
        foreach (['patient_id', 'examination_id', 'dentist_id', 'tooth_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<=', $filters['to'].' 23:59:59');
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereHas('patient', fn ($q) => $q->where('clinic_id', $branch->clinic_id)
                ->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$filters['q']]));
        }
        $page = $query->orderBy($filters['sort'] ?? 'created_at', $filters['dir'] ?? 'desc')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'patient_id', 'examination_id', 'dentist_id', 'tooth_id', 'status', 'created_at'])
            ->appends($filters);
        $numbers = $this->patients->clinicalPatients($branch)->whereIn('patients.id', $page->getCollection()->pluck('patient_id'))->pluck('patient_no', 'patients.id');
        foreach ($page as $item) {
            $item->setAttribute('patient_no', $numbers[$item->patient_id] ?? null);
        }

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page);
        }
        $permissions = $this->access->permissions($request->user(), $branch);
        Inertia::encryptHistory();

        return Inertia::render('clinic/diagnoses/index', [
            'base' => route('clinic.diagnoses.index', [$clinic, $branch], false),
            'branchName' => $branch->name, 'diagnoses' => $page, 'filters' => $filters,
            'teeth' => DB::table('teeth')->orderBy('tooth_code')->get(['id', 'tooth_code', 'tooth_name']),
            'dentists' => DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
                ->where(['d.clinic_id' => $branch->clinic_id, 'e.clinic_id' => $branch->clinic_id, 'a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id])
                ->distinct()->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']),
            'canCreate' => in_array(Permission::CREATE_DIAGNOSES, $permissions, true),
        ]);
    }

    /** Choices for recording a diagnosis: the user's own dentist records, patients, examinations, teeth and reviewed codes. */
    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array(Permission::CREATE_DIAGNOSES, $this->access->permissions($user, $branch), true), 403);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'patient_id' => ['integer', 'min:1']]);
        $visible = $this->patients->clinicalPatients($branch)->whereIn('patients.status', ['active', 'inactive']);
        $patients = isset($input['patient_id']) ? [] : (clone $visible)->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$input['q'] ?? ''])
            ->orderBy('patient_no')->limit(30)->get(['patients.id', 'patients.patient_no']);
        $examinations = isset($input['patient_id'])
            ? Examination::forBranch($branch->clinic_id, $branch->id)->whereIn('patient_id', (clone $visible)->where('patients.id', $input['patient_id'])->select('patients.id'))
                ->orderByDesc('examined_at')->get(['id', 'status', 'examined_at'])
            : [];
        $dentists = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active', 'e.clinic_id' => $branch->clinic_id,
                'e.user_id' => $user->id, 'e.status' => 'active', 'a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.status' => 'active'])
            ->distinct()->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']);

        return response()->json([
            'patients' => $patients, 'examinations' => $examinations, 'dentists' => $dentists,
            'teeth' => DB::table('teeth')->orderBy('tooth_code')->get(['id', 'tooth_code', 'dentition_type', 'tooth_name']),
            'codes' => $this->service->usableCodes(),
            'languages' => DB::table('locales')->where('is_active', true)->orderBy('code')->pluck('code'),
        ]);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $diagnosis): JsonResponse
    {
        $row = $this->service->detail($request->user(), $branch, $diagnosis);
        $user = $request->user();
        $permissions = $this->access->permissions($user, $branch);
        $patient = $row->patient()->where('clinic_id', $branch->clinic_id)->firstOrFail(['patient_no', 'status']);
        $actor = in_array($patient->getRawOriginal('status'), ['active', 'inactive'], true) && $this->policy->isDiagnosingDentist($user, $branch, $row->dentist_id);
        $can = fn (string $permission, DiagnosisStatus $target): bool => $actor && $row->status->canBecome($target) && in_array($permission, $permissions, true);
        $row->setAttribute('patient_no', $patient->getAttribute('patient_no'));
        $row->setAttribute('code_name', DB::table('diagnosis_codes')->where('code', $row->diagnosis_code)->value('english_name'));
        $row->setAttribute('abilities', [
            'confirm' => $can(Permission::CONFIRM_DIAGNOSES, DiagnosisStatus::Confirmed),
            'resolve' => $can(Permission::RESOLVE_DIAGNOSES, DiagnosisStatus::Resolved),
            'void' => $can(Permission::VOID_DIAGNOSES, DiagnosisStatus::EnteredInError),
        ]);

        return response()->json($row->makeVisible(['diagnosis_code', 'diagnosis_text']))->header('Cache-Control', 'private, no-store');
    }

    public function write(DiagnosisRequest $request, string $clinic, ClinicBranch $branch, ?int $diagnosis = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $row = match ($request->action()) {
            'create' => $this->service->create($actor, $branch, $data),
            'confirm' => $this->service->confirm($actor, $branch, $diagnosis),
            'resolve' => $this->service->resolve($actor, $branch, $diagnosis),
            'void' => $this->service->void($actor, $branch, $diagnosis),
        };

        return response()->json($row->only(['id', 'status']), $diagnosis === null ? 201 : 200);
    }
}
