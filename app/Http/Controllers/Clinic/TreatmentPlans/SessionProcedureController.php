<?php

namespace App\Http\Controllers\Clinic\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\SessionProcedureStatus;
use App\Enums\TreatmentSessionStatus;
use App\Http\Requests\TreatmentPlans\SessionProcedureRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Policies\SessionProcedurePolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\TreatmentPlans\SessionProcedureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SessionProcedureController
{
    public function __construct(private readonly SessionProcedureService $service, private readonly BranchMembershipAccess $access,
        private readonly SessionProcedurePolicy $policy, private readonly TreatmentPlanPolicy $planPolicy) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $session): JsonResponse
    {
        $filters = $request->validate([
            'status' => [Rule::enum(SessionProcedureStatus::class)], 'clinic_service_id' => ['integer', 'min:1'], 'currency_code' => ['string', 'regex:/\A[A-Z]{3}\z/'],
            'q' => ['nullable', 'string', 'max:100'], 'sort' => [Rule::in(['performed_at', 'actual_fee', 'status', 'clinic_service_id'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $sessionRow = $this->service->session($request->user(), $branch, $session);
        $query = $this->service->visible($request->user(), $branch, $session)
            ->join('clinic_services as s', fn ($join) => $join->on('s.clinic_id', '=', 'session_procedures.clinic_id')->on('s.id', '=', 'session_procedures.clinic_service_id'));
        foreach (['status', 'clinic_service_id', 'currency_code'] as $field) {
            if (isset($filters[$field])) {
                $query->where('session_procedures.'.$field, $filters[$field]);
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $query->where(fn ($q) => $q->whereRaw('instr(lower(s.code),lower(?)) > 0', [$filters['q']])->orWhereRaw('instr(lower(s.display_name),lower(?)) > 0', [$filters['q']]));
        }
        $canSeeTeeth = $this->policy->mayViewTeeth($request->user(), $branch);
        $teeth = $canSeeTeeth
            ? '(SELECT group_concat(display_code, \',\') FROM (SELECT coalesce(m.display_code, t.tooth_code) AS display_code FROM procedure_teeth pt JOIN teeth t ON t.id = pt.tooth_id'
                .' LEFT JOIN tooth_number_mappings m ON m.tooth_id = t.id AND m.numbering_system_code = ?'
                .' WHERE pt.clinic_id = session_procedures.clinic_id AND pt.procedure_id = session_procedures.id ORDER BY t.tooth_code)) as tooth_codes'
            : 'NULL as tooth_codes';
        $page = $query->orderBy('session_procedures.'.($filters['sort'] ?? 'performed_at'), $filters['dir'] ?? 'asc')->orderBy('session_procedures.id')
            ->select(['session_procedures.id', 'session_procedures.session_id', 'session_procedures.plan_item_id', 'session_procedures.clinic_service_id',
                'session_procedures.actual_fee', 'session_procedures.currency_code', 'session_procedures.performed_at', 'session_procedures.status',
                's.code as service_code', 's.display_name as service_name'])
            ->selectRaw($teeth, $canSeeTeeth ? [$this->numbering($branch->clinic_id)] : [])
            ->paginate($filters['per_page'] ?? 25)
            ->appends($filters);
        $permissions = $this->access->permissions($request->user(), $branch);

        return response()->json(array_merge($page->toArray(), ['abilities' => ['create' => in_array(Permission::CREATE_SESSION_PROCEDURES, $permissions, true)
            && $this->patientIsOpen($branch, $sessionRow->patient_id)
            && in_array($sessionRow->status, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress], true)]]));
    }

    /** Choices for adding a procedure: active services with their current prices, active currencies, the session's currency and the accepted items of its plan. */
    public function options(Request $request, string $clinic, ClinicBranch $branch, int $session): JsonResponse
    {
        $user = $request->user();
        $this->policy->authorize($user, $branch, 'create');
        $sessionRow = $this->service->session($user, $branch, $session);
        $today = now('UTC')->toDateString();
        $services = DB::table('clinic_services')->where(['clinic_id' => $sessionRow->clinic_id, 'is_active' => 1])->orderBy('code')->get(['id', 'code', 'display_name']);
        $prices = DB::table('clinic_service_prices')->where(['clinic_id' => $sessionRow->clinic_id, 'is_active' => 1])->where('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $today))->get(['clinic_service_id', 'currency_code', 'unit_price']);
        $seesItemTeeth = in_array(Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, $this->access->permissions($user, $branch), true);
        $items = $sessionRow->plan_id !== null && $this->policy->mayViewPlanItems($user, $branch)
            ? DB::table('treatment_plan_items')->where(['clinic_id' => $sessionRow->clinic_id, 'plan_id' => $sessionRow->plan_id, 'patient_id' => $sessionRow->patient_id, 'status' => 'accepted'])
                ->orderBy('priority')->orderBy('id')->get(['id', 'clinic_service_id', 'estimated_fee', 'currency_code', 'priority', 'diagnosis_id'])
                ->map(function ($i) use ($sessionRow, $seesItemTeeth): array {
                    $tooth = DB::table('diagnoses')->where(['clinic_id' => $sessionRow->clinic_id, 'id' => $i->diagnosis_id])->value('tooth_id');
                    // Preselection only: the item's own teeth, else the diagnosis tooth.
                    $teeth = $seesItemTeeth ? DB::table('treatment_plan_item_teeth')->where(['clinic_id' => $sessionRow->clinic_id, 'plan_item_id' => $i->id])
                        ->orderBy('tooth_id')->pluck('tooth_id')->all() : [];

                    return ['id' => $i->id, 'clinic_service_id' => $i->clinic_service_id, 'estimated_fee' => $i->estimated_fee, 'currency_code' => $i->currency_code,
                        'priority' => $i->priority, 'tooth_id' => $tooth, 'tooth_ids' => $teeth !== [] ? $teeth : ($tooth === null ? [] : [$tooth])];
                })
            : [];
        $used = DB::table('session_procedures')->where(['clinic_id' => $sessionRow->clinic_id, 'session_id' => $sessionRow->id])->where('status', '!=', 'entered_in_error')->value('currency_code');

        return response()->json(['services' => $services->map(fn ($s) => (array) $s + ['prices' => $prices->where('clinic_service_id', $s->id)
            ->map(fn ($p) => ['currency_code' => $p->currency_code, 'unit_price' => $p->unit_price])->values()->all()])->values(),
            'currencies' => DB::table('currencies')->where('is_active', 1)->orderBy('code')->get(['code', 'minor_units']), 'session_currency' => $used, 'plan_items' => $items, 'can_add_teeth' => in_array(Permission::CREATE_PROCEDURE_TEETH, $this->access->permissions($user, $branch), true),
            'teeth' => $this->policy->mayViewTeeth($user, $branch) ? DB::table('teeth as t')->leftJoin('tooth_number_mappings as m', fn ($j) => $j->on('m.tooth_id', '=', 't.id')->where('m.numbering_system_code', $this->numbering($branch->clinic_id)))
                ->orderBy('t.tooth_code')->get(['t.id', 't.tooth_code', 't.tooth_name', 't.dentition_type', DB::raw('coalesce(m.display_code, t.tooth_code) as display_code')]) : []]);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $session, int $procedure): JsonResponse
    {
        $user = $request->user();
        $sessionRow = $this->service->session($user, $branch, $session);
        $row = $this->service->detail($user, $branch, $session, $procedure);
        $permissions = $this->access->permissions($user, $branch);
        $has = fn (string $permission): bool => in_array($permission, $permissions, true);
        $open = $this->patientIsOpen($branch, $sessionRow->patient_id);
        $dentist = $this->planPolicy->isPrimaryDentist($user, $branch, $sessionRow->dentist_id);
        $sessionStatus = $sessionRow->status;
        $status = $row->status;
        $service = DB::table('clinic_services')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->clinic_service_id])->first(['code', 'display_name']);
        $row->setAttribute('service_code', $service?->code);
        $row->setAttribute('service_name', $service?->display_name);
        $row->setAttribute('abilities', [
            'update' => $has(Permission::UPDATE_SESSION_PROCEDURES) && $open && (($status === SessionProcedureStatus::Planned
                && in_array($sessionStatus, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress], true))
                || ($status === SessionProcedureStatus::Performed && in_array($sessionStatus, [TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed], true))),
            'perform' => $has(Permission::PERFORM_SESSION_PROCEDURES) && $open && $dentist && $status === SessionProcedureStatus::Planned && $sessionStatus === TreatmentSessionStatus::InProgress,
            'sign' => $has(Permission::SIGN_SESSION_PROCEDURES) && $open && $dentist && $status === SessionProcedureStatus::Performed
                && in_array($sessionStatus, [TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed], true),
            'void' => $has(Permission::VOID_SESSION_PROCEDURES) && $status->isLive() && ($open || $status === SessionProcedureStatus::Planned)
                && in_array($sessionStatus, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed], true),
            'teeth' => $has(Permission::UPDATE_SESSION_PROCEDURES) && $open && $status === SessionProcedureStatus::Planned
                && in_array($sessionStatus, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress], true)
                && ($has(Permission::CREATE_PROCEDURE_TEETH) || $has(Permission::UPDATE_PROCEDURE_TEETH)),
        ]);
        $row->setAttribute('teeth_list', $has(Permission::VIEW_PROCEDURE_TEETH) ? $this->teethOf($row->clinic_id, $row->id) : null);

        return response()->json($row)->header('Cache-Control', 'private, no-store');
    }

    public function write(SessionProcedureRequest $request, string $clinic, ClinicBranch $branch, int $session, ?int $procedure = null): JsonResponse
    {
        $actor = $request->user();
        $action = $request->action();
        $row = match ($action) {
            'teeth' => $this->service->setTeeth($actor, $branch, $session, (int) $procedure, $request->validated()),
            'create' => $this->service->create($actor, $branch, $session, $request->validated()),
            'update' => $this->service->update($actor, $branch, $session, (int) $procedure, $request->validated()),
            default => $this->service->act($actor, $branch, $session, $action, (int) $procedure, $request->validated()),
        };

        return response()->json($row->only(['id', 'status', 'session_id']), $action === 'create' ? 201 : 200);
    }

    /** The teeth of one visible procedure (needs tooth view). */
    public function teeth(Request $request, string $clinic, ClinicBranch $branch, int $session, int $procedure): JsonResponse
    {
        $row = $this->service->visible($request->user(), $branch, $session)->findOrFail($procedure);

        return response()->json(['data' => $this->teethOf($row->clinic_id, $row->id)]);
    }

    /** @return list<array<string, mixed>> */
    private function teethOf(int|string $clinicId, int|string $procedureId): array
    {
        $rows = DB::table('procedure_teeth as pt')->join('teeth as t', 't.id', '=', 'pt.tooth_id')
            ->leftJoin('tooth_number_mappings as m', fn ($j) => $j->on('m.tooth_id', '=', 't.id')->where('m.numbering_system_code', $this->numbering($clinicId)))
            ->where(['pt.clinic_id' => $clinicId, 'pt.procedure_id' => $procedureId])->orderBy('t.tooth_code')
            ->get(['t.id as tooth_id', 't.tooth_code', 't.tooth_name', 't.dentition_type', DB::raw('coalesce(m.display_code, t.tooth_code) as display_code')])->map(fn ($r): array => (array) $r)->all();

        return array_values($rows);
    }

    /** The clinic's own tooth numbering system (FDI unless its settings say otherwise). */
    private function numbering(int|string $clinicId): string
    {
        $code = DB::table('clinic_settings')->where('clinic_id', $clinicId)->value('default_dental_numbering_code');

        return is_string($code) && preg_match('/\A[a-z0-9_]{1,32}\z/', $code) === 1 ? $code : 'fdi';
    }

    private function patientIsOpen(ClinicBranch $branch, int $patientId): bool
    {
        $status = DB::table('patients')->where(['clinic_id' => $branch->clinic_id, 'id' => $patientId])->value('status');

        return ! in_array($status, [PatientStatus::Deceased->value, PatientStatus::Merged->value], true);
    }
}
