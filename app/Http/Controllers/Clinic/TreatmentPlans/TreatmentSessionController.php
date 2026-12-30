<?php

namespace App\Http\Controllers\Clinic\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\TreatmentPlanStatus;
use App\Enums\TreatmentSessionStatus;
use App\Http\Requests\TreatmentPlans\TreatmentSessionRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\TreatmentMaterialUsagePolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Policies\TreatmentSessionPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\TreatmentPlans\TreatmentSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class TreatmentSessionController
{
    public function __construct(private readonly TreatmentSessionService $service, private readonly BranchMembershipAccess $access,
        private readonly TreatmentSessionPolicy $policy, private readonly TreatmentPlanPolicy $planPolicy, private readonly PatientBranchAccessPolicy $patients) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'patient_id' => ['integer', 'min:1'], 'dentist_id' => ['integer', 'min:1'], 'plan_id' => ['integer', 'min:1'], 'status' => [Rule::enum(TreatmentSessionStatus::class)],
            'q' => ['nullable', 'string', 'max:100'], 'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
            'sort' => [Rule::in(['created_at', 'started_at', 'status', 'dentist_id'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $user = $request->user();
        $query = $this->service->visible($user, $branch);
        foreach (['patient_id', 'dentist_id', 'plan_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where('treatment_sessions.'.$field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->whereRaw('date(coalesce(treatment_sessions.started_at, treatment_sessions.created_at)) >= ?', [$filters['from']]);
        }
        if (isset($filters['to'])) {
            $query->whereRaw('date(coalesce(treatment_sessions.started_at, treatment_sessions.created_at)) <= ?', [$filters['to']]);
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereIn('treatment_sessions.patient_id', $this->patients->clinicalPatients($branch)
                ->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$filters['q']])->select('patients.id'));
        }
        $page = $query->orderBy('treatment_sessions.'.($filters['sort'] ?? 'created_at'), $filters['dir'] ?? 'desc')->orderByDesc('treatment_sessions.id')
            ->paginate($filters['per_page'] ?? 25, ['treatment_sessions.id', 'treatment_sessions.patient_id', 'treatment_sessions.plan_id', 'treatment_sessions.appointment_id',
                'treatment_sessions.dentist_id', 'treatment_sessions.room_id', 'treatment_sessions.started_at', 'treatment_sessions.completed_at', 'treatment_sessions.status',
                'treatment_sessions.created_at'])
            ->appends($filters);
        $numbers = $this->patients->clinicalPatients($branch)->whereIn('patients.id', $page->getCollection()->pluck('patient_id'))->pluck('patient_no', 'patients.id');
        foreach ($page as $row) {
            $row->setAttribute('patient_no', $numbers[$row->patient_id] ?? null);
        }
        $permissions = $this->access->permissions($user, $branch);
        $canCreate = in_array(Permission::CREATE_TREATMENT_SESSIONS, $permissions, true);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json(array_merge($page->toArray(), ['abilities' => ['create' => $canCreate]]));
        }
        Inertia::encryptHistory();

        return Inertia::render('clinic/treatment-sessions/index', [
            'base' => route('clinic.treatment_sessions.index', [$clinic, $branch], false),
            'branchName' => $branch->name, 'sessions' => $page, 'filters' => $filters, 'canCreate' => $canCreate,
            'dentists' => DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
                ->where(['d.clinic_id' => $branch->clinic_id, 'e.clinic_id' => $branch->clinic_id, 'a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id])
                ->distinct()->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']),
        ]);
    }

    /** Choices for planning a session: patients by number, then for one patient the usable plans and appointments, the branch's dentists and rooms. */
    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $user = $request->user();
        $this->policy->authorize($user, $branch, 'create');
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'patient_id' => ['integer', 'min:1']]);
        $visible = $this->patients->clinicalPatients($branch)->whereIn('patients.status', ['active', 'inactive']);
        $patients = isset($input['patient_id']) ? [] : (clone $visible)->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$input['q'] ?? ''])
            ->orderBy('patient_no')->limit(30)->get(['patients.id', 'patients.patient_no']);
        $known = isset($input['patient_id']) && (clone $visible)->where('patients.id', $input['patient_id'])->exists();
        $plans = $known && $this->policy->mayViewPlans($user, $branch)
            ? DB::table('treatment_plans')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $input['patient_id']])
                ->whereIn('status', [TreatmentPlanStatus::Accepted->value, TreatmentPlanStatus::InProgress->value])->orderBy('id')->get(['id', 'plan_no', 'status'])
            : [];
        $appointments = $known
            ? DB::table('appointments as a')->where(['a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.patient_id' => $input['patient_id']])->whereNull('a.deleted_at')
                ->whereIn('a.status', ['confirmed', 'arrived', 'in_treatment', 'completed'])
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('treatment_sessions as s')->whereColumn('s.appointment_id', 'a.id')->where('s.status', '!=', 'cancelled'))
                ->orderByDesc('a.starts_at')->limit(30)->get(['a.id', 'a.appointment_no', 'a.starts_at', 'a.status'])
            : [];

        return response()->json(['patients' => $patients, 'plans' => $plans, 'appointments' => $appointments,
            'dentists' => DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
                ->where(['d.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active', 'e.clinic_id' => $branch->clinic_id, 'a.clinic_id' => $branch->clinic_id,
                    'a.branch_id' => $branch->id, 'a.status' => 'active'])->distinct()->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']),
            'rooms' => DB::table('clinic_rooms')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'is_active' => 1])->whereNull('deleted_at')
                ->orderBy('code')->get(['id', 'code', 'name'])]);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $session): JsonResponse
    {
        $user = $request->user();
        $row = $this->service->detail($user, $branch, $session);
        $permissions = $this->access->permissions($user, $branch);
        $has = fn (string $permission): bool => in_array($permission, $permissions, true);
        $open = ! in_array(DB::table('patients')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->patient_id])->value('status'),
            [PatientStatus::Deceased->value, PatientStatus::Merged->value], true);
        $dentist = $this->planPolicy->isPrimaryDentist($user, $branch, $row->dentist_id);
        $status = $row->status;
        $row->makeVisible('clinical_notes');
        $row->setAttribute('patient_no', DB::table('patients')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->patient_id])->value('patient_no'));
        $row->setAttribute('plan_no', $row->plan_id !== null && $this->policy->mayViewPlans($user, $branch)
            ? DB::table('treatment_plans')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->plan_id])->value('plan_no') : null);
        $procedures = $this->service->procedureCounts($row);
        $row->setAttribute('procedure_counts', $procedures);
        $row->setAttribute('can_view_materials', app(TreatmentMaterialUsagePolicy::class)->abilities($user, $branch)['view']);
        $row->setAttribute('abilities', [
            'update' => $has(Permission::UPDATE_TREATMENT_SESSIONS) && $open && in_array($status, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed], true),
            'start' => $has(Permission::PROGRESS_TREATMENT_SESSIONS) && $open && $dentist && $status === TreatmentSessionStatus::Planned,
            'complete' => $has(Permission::PROGRESS_TREATMENT_SESSIONS) && $open && $dentist && $status === TreatmentSessionStatus::InProgress,
            'sign' => $has(Permission::SIGN_TREATMENT_SESSIONS) && $open && $dentist && $status === TreatmentSessionStatus::Completed,
            'cancel' => $has(Permission::CANCEL_TREATMENT_SESSIONS) && in_array($status, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress], true)
                && $procedures['performed'] + $procedures['signed'] === 0,
        ]);

        return response()->json($row)->header('Cache-Control', 'private, no-store');
    }

    public function write(TreatmentSessionRequest $request, string $clinic, ClinicBranch $branch, ?int $session = null): JsonResponse
    {
        $actor = $request->user();
        $action = $request->action();
        $row = match ($action) {
            'create' => $this->service->create($actor, $branch, $request->validated()),
            'update' => $this->service->update($actor, $branch, (int) $session, $request->validated()),
            default => $this->service->act($actor, $branch, $action, (int) $session),
        };

        return response()->json($row->only(['id', 'status']), $action === 'create' ? 201 : 200);
    }
}
