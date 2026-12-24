<?php

namespace App\Http\Controllers\Clinic\TreatmentPlans;

use App\Enums\TreatmentPlanStatus;
use App\Http\Requests\TreatmentPlans\TreatmentPlanRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\TreatmentPlans\TreatmentPlanItemService;
use App\Services\TreatmentPlans\TreatmentPlanService;
use App\Services\TreatmentPlans\TreatmentSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class TreatmentPlanController
{
    public function __construct(private readonly TreatmentPlanService $service, private readonly BranchMembershipAccess $access,
        private readonly TreatmentPlanPolicy $policy, private readonly PatientBranchAccessPolicy $patients,
        private readonly TreatmentPlanItemService $items, private readonly TreatmentSessionService $sessions) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'patient_id' => ['integer', 'min:1'], 'primary_dentist_id' => ['integer', 'min:1'], 'status' => [Rule::enum(TreatmentPlanStatus::class)],
            'q' => ['nullable', 'string', 'max:100'], 'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
            'sort' => [Rule::in(['plan_date', 'status', 'plan_no', 'primary_dentist_id'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $query = $this->service->visible($request->user(), $branch);
        foreach (['patient_id', 'primary_dentist_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('plan_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('plan_date', '<=', $filters['to']);
        }
        if (($filters['q'] ?? '') !== '') {
            $query->where(fn ($q) => $q->whereRaw('instr(lower(plan_no),lower(?)) > 0', [$filters['q']])
                ->orWhereHas('patient', fn ($p) => $p->where('clinic_id', $branch->clinic_id)
                    ->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$filters['q']])));
        }
        $page = $query->orderBy($filters['sort'] ?? 'plan_date', $filters['dir'] ?? 'desc')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'patient_id', 'primary_dentist_id', 'plan_no', 'plan_date', 'status', 'supersedes_plan_id'])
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

        return Inertia::render('clinic/treatment-plans/index', [
            'base' => route('clinic.treatment_plans.index', [$clinic, $branch], false),
            'branchName' => $branch->name, 'plans' => $page, 'filters' => $filters,
            'dentists' => DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
                ->where(['d.clinic_id' => $branch->clinic_id, 'e.clinic_id' => $branch->clinic_id, 'a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id])
                ->distinct()->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']),
            'canCreate' => in_array(Permission::CREATE_TREATMENT_PLANS, $permissions, true),
        ]);
    }

    /** Choices for making a plan: patients by number, a patient's usable consents, the user's own dentist records. */
    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array(Permission::CREATE_TREATMENT_PLANS, $this->access->permissions($user, $branch), true), 403);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'patient_id' => ['integer', 'min:1']]);
        $visible = $this->patients->clinicalPatients($branch)->whereIn('patients.status', ['active', 'inactive']);
        $patients = isset($input['patient_id']) ? [] : (clone $visible)->whereRaw('instr(lower(patient_no),lower(?)) > 0', [$input['q'] ?? ''])
            ->orderBy('patient_no')->limit(30)->get(['patients.id', 'patients.patient_no']);
        $consents = isset($input['patient_id']) && (clone $visible)->where('patients.id', $input['patient_id'])->exists()
            ? $this->service->usableConsents($branch, (int) $input['patient_id']) : [];
        $dentists = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active', 'e.clinic_id' => $branch->clinic_id,
                'e.user_id' => $user->id, 'e.status' => 'active', 'a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.status' => 'active'])
            ->distinct()->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']);

        return response()->json(['patients' => $patients, 'consents' => $consents, 'dentists' => $dentists]);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $plan): JsonResponse
    {
        $row = $this->service->detail($request->user(), $branch, $plan);
        $user = $request->user();
        $permissions = $this->access->permissions($user, $branch);
        $patient = $row->patient()->where('clinic_id', $branch->clinic_id)->firstOrFail(['patient_no', 'status']);
        $open = in_array($patient->getRawOriginal('status'), ['active', 'inactive'], true);
        $dentist = $this->policy->isPrimaryDentist($user, $branch, $row->primary_dentist_id);
        $consentGiven = $this->service->consentIsGiven($row);
        $counts = $this->items->counts($row);
        $row->setAttribute('item_counts', $counts);
        $sessionCounts = $this->sessions->counts($row);
        $row->setAttribute('session_counts', $sessionCounts);
        $has = fn (string $permission): bool => in_array($permission, $permissions, true);
        $can = fn (TreatmentPlanStatus $target, string $permission, bool $dentistOnly, bool $needsConsent = false): bool => $has($permission)
            && $open && $row->status->canBecome($target) && (! $dentistOnly || $dentist) && (! $needsConsent || $consentGiven);
        $consent = $row->consent_id === null ? null : DB::table('patient_consents as c')->join('consent_template_versions as v', 'v.id', '=', 'c.template_version_id')
            ->join('consent_templates as t', 't.id', '=', 'v.template_id')->where(['c.clinic_id' => $branch->clinic_id, 'c.id' => $row->consent_id])
            ->first(['c.id', 'c.consent_status', 'c.given_at', 't.consent_type']);
        $row->setAttribute('patient_no', $patient->getAttribute('patient_no'));
        $row->setAttribute('consent', $consent);
        $row->setAttribute('consent_given', $consentGiven);
        $row->setAttribute('supersedes_plan_no', $row->supersedes_plan_id === null ? null
            : DB::table('treatment_plans')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->supersedes_plan_id])->value('plan_no'));
        $row->setAttribute('superseded_by', DB::table('treatment_plans')->where(['clinic_id' => $branch->clinic_id, 'supersedes_plan_id' => $row->id])
            ->first(['id', 'plan_no']));
        $row->setAttribute('abilities', [
            'update' => $has(Permission::UPDATE_TREATMENT_PLANS) && $open && $dentist && $row->status === TreatmentPlanStatus::Draft,
            'propose' => $can(TreatmentPlanStatus::Proposed, Permission::PROPOSE_TREATMENT_PLANS, true) && array_sum($counts) - $counts['cancelled'] > 0,
            'accept' => $can(TreatmentPlanStatus::Accepted, Permission::ACCEPT_TREATMENT_PLANS, false, true) && $counts['proposed'] > 0,
            'reject' => $can(TreatmentPlanStatus::Rejected, Permission::REJECT_TREATMENT_PLANS, false)
                && $sessionCounts['in_progress'] + $sessionCounts['completed'] === 0,
            'start' => $can(TreatmentPlanStatus::InProgress, Permission::PROGRESS_TREATMENT_PLANS, true, true),
            'complete' => $can(TreatmentPlanStatus::Completed, Permission::PROGRESS_TREATMENT_PLANS, true) && $counts['proposed'] + $counts['accepted'] === 0
                && $sessionCounts['planned'] + $sessionCounts['in_progress'] + $sessionCounts['completed'] === 0,
            'cancel' => $has(Permission::CANCEL_TREATMENT_PLANS) && $row->status->canBecome(TreatmentPlanStatus::Cancelled)
                && $sessionCounts['in_progress'] + $sessionCounts['completed'] === 0,
            'revise' => $has(Permission::REVISE_TREATMENT_PLANS) && $open && $dentist && $row->status->canBeRevised() && $row->getAttribute('superseded_by') === null,
        ]);

        return response()->json($row->makeVisible(['notes']))->header('Cache-Control', 'private, no-store');
    }

    public function write(TreatmentPlanRequest $request, string $clinic, ClinicBranch $branch, ?int $plan = null): JsonResponse
    {
        $actor = $request->user();
        $action = $request->action();
        $data = $request->validated();
        $row = match ($action) {
            'create' => $this->service->create($actor, $branch, $data),
            'update' => $this->service->update($actor, $branch, (int) $plan, $data),
            default => $this->service->act($actor, $branch, $action, (int) $plan, $data),
        };

        return response()->json($row->only(['id', 'status', 'plan_no']), in_array($action, ['create', 'revise'], true) ? 201 : 200);
    }
}
