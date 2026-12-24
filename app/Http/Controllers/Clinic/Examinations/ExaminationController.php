<?php

namespace App\Http\Controllers\Clinic\Examinations;

use App\Enums\ExaminationStatus;
use App\Http\Requests\Examinations\ExaminationRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Policies\ExaminationPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Examinations\ExaminationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ExaminationController
{
    public function __construct(private readonly ExaminationService $service, private readonly BranchMembershipAccess $access,
        private readonly ExaminationPolicy $policy, private readonly PatientBranchAccessPolicy $patients) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'patient_id' => ['integer', 'min:1'], 'dentist_id' => ['integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'], 'status' => [Rule::enum(ExaminationStatus::class)],
            'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
            'sort' => [Rule::in(['examined_at', 'patient_id', 'status', 'dentist_id'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $query = $this->service->visible($request->user(), $branch);
        foreach (['patient_id', 'dentist_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('examined_at', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('examined_at', '<=', $filters['to'].' 23:59:59');
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereHas('patient', fn ($q) => $q->where('clinic_id', $branch->clinic_id)
                ->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$filters['q']]));
        }
        $page = $query->orderBy($filters['sort'] ?? 'examined_at', $filters['dir'] ?? 'desc')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'patient_id', 'dentist_id', 'appointment_id', 'examined_at', 'status'])
            ->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page);
        }
        $numbers = $this->patients->clinicalPatients($branch)->whereIn('patients.id', $page->getCollection()->pluck('patient_id'))->pluck('patient_no', 'patients.id');
        foreach ($page as $item) {
            $item->setAttribute('patient_no', $numbers[$item->patient_id] ?? null);
        }
        $permissions = $this->access->permissions($request->user(), $branch);
        $dentists = DB::table('dentists as d')->join('employees as e', 'd.employee_id', '=', 'e.id')
            ->join('dentist_branch_assignments as a', 'd.id', '=', 'a.dentist_id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'e.clinic_id' => $branch->clinic_id,
                'a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id])
            ->select('d.id', 'e.first_name', 'e.last_name')
            ->selectRaw("max(case when a.status='active' and d.professional_status='active' and e.status='active' then 1 else 0 end) as available")
            ->groupBy('d.id', 'e.first_name', 'e.last_name')->orderBy('e.last_name')->get();
        Inertia::encryptHistory();

        return Inertia::render('clinic/examinations/index', [
            'base' => route('clinic.examinations.index', [$clinic, $branch], false),
            'branchName' => $branch->name, 'examinations' => $page, 'filters' => $filters,
            'dentists' => $dentists,
            'noteLanguages' => DB::table('locales')->where('is_active', true)->orderBy('code')->pluck('code'),
            'canCreate' => in_array(Permission::CREATE_EXAMINATIONS, $permissions, true),
        ]);
    }

    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $grants = $this->access->permissions($request->user(), $branch);
        abort_unless(array_intersect($grants, [Permission::CREATE_EXAMINATIONS, Permission::UPDATE_EXAMINATIONS]) !== [], 403);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'patient_id' => ['integer', 'min:1']]);
        $query = $this->patients->clinicalPatients($branch)->whereIn('patients.status', ['active', 'inactive']);
        if (! isset($input['patient_id'])) {
            abort_unless(in_array(Permission::CREATE_EXAMINATIONS, $grants, true), 403);

            return response()->json($query->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$input['q'] ?? ''])
                ->orderBy('patient_no')->limit(30)->get(['patients.id', 'patients.patient_no']));
        }
        $patient = $query->findOrFail((int) $input['patient_id'], ['patients.id']);
        $appointments = DB::table('appointments')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id,
            'patient_id' => $patient->id])->whereNull('deleted_at')->whereIn('status', ['arrived', 'in_treatment', 'completed'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('examinations')
                ->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
                ->whereColumn('examinations.appointment_id', 'appointments.id'))
            ->orderByDesc('starts_at')->get(['id', 'appointment_no', 'starts_at']);

        return response()->json($appointments);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $examination): JsonResponse
    {
        $row = $this->service->detail($request->user(), $branch, $examination);
        $text = ['chief_complaint', 'clinical_notes'];
        $row->versions->makeVisible($text);
        $user = $request->user();
        $permissions = $this->access->permissions($user, $branch);
        $examiner = $this->policy->isExaminer($user, $branch, $row->dentist_id);
        $patient = $row->patient()->where('clinic_id', $branch->clinic_id)->firstOrFail(['patient_no', 'status']);
        $open = in_array($patient->getRawOriginal('status'), ['active', 'inactive'], true);
        $row->setAttribute('patient_no', $patient->getAttribute('patient_no'));
        $row->setAttribute('abilities', [
            'update' => $open && ! $row->status->isSigned() && in_array(Permission::UPDATE_EXAMINATIONS, $permissions, true),
            'sign' => $open && $examiner && ! $row->status->isSigned() && in_array(Permission::SIGN_EXAMINATIONS, $permissions, true),
            'amend' => $open && $examiner && $row->status->isSigned() && (int) $row->signed_by === $user->id && in_array(Permission::AMEND_EXAMINATIONS, $permissions, true),
        ]);

        return response()->json($row->makeVisible($text))->header('Cache-Control', 'private, no-store');
    }

    public function write(ExaminationRequest $request, string $clinic, ClinicBranch $branch, ?int $examination = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $row = match ($request->action()) {
            'create' => $this->service->create($actor, $branch, $data),
            'update' => $this->service->update($actor, $branch, $examination, $data),
            'sign' => $this->service->sign($actor, $branch, $examination),
            'amend' => $this->service->amend($actor, $branch, $examination, $data),
        };

        return response()->json($row->only(['id', 'status']), $examination === null ? 201 : 200);
    }
}
