<?php

namespace App\Http\Controllers\Clinic\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\TreatmentPlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Http\Requests\TreatmentPlans\TreatmentPlanItemRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Policies\TreatmentPlanItemPolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\TreatmentPlans\TreatmentPlanItemService;
use App\Services\TreatmentPlans\TreatmentPlanItemToothService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TreatmentPlanItemController
{
    public function __construct(private readonly TreatmentPlanItemService $service, private readonly BranchMembershipAccess $access,
        private readonly TreatmentPlanItemPolicy $policy, private readonly TreatmentPlanPolicy $planPolicy,
        private readonly TreatmentPlanItemToothService $teeth) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $plan): JsonResponse
    {
        $filters = $request->validate([
            'status' => [Rule::enum(TreatmentPlanItemStatus::class)], 'clinic_service_id' => ['integer', 'min:1'], 'currency_code' => ['string', 'regex:/\A[A-Z]{3}\z/'],
            'q' => ['nullable', 'string', 'max:100'], 'sort' => [Rule::in(['priority', 'estimated_fee', 'status', 'clinic_service_id'])],
            'dir' => [Rule::in(['asc', 'desc'])], 'page' => ['integer', 'min:1'], 'per_page' => [Rule::in([10, 25, 50, 100])],
        ]);
        $planRow = $this->service->plan($request->user(), $branch, $plan);
        $query = $this->service->visible($request->user(), $branch, $plan)
            ->join('clinic_services as s', fn ($join) => $join->on('s.clinic_id', '=', 'treatment_plan_items.clinic_id')->on('s.id', '=', 'treatment_plan_items.clinic_service_id'));
        foreach (['status', 'clinic_service_id', 'currency_code'] as $field) {
            if (isset($filters[$field])) {
                $query->where('treatment_plan_items.'.$field, $filters[$field]);
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $query->where(fn ($q) => $q->whereRaw('instr(lower(s.code),lower(?)) > 0', [$filters['q']])->orWhereRaw('instr(lower(s.display_name),lower(?)) > 0', [$filters['q']]));
        }
        $page = $query->orderBy('treatment_plan_items.'.($filters['sort'] ?? 'priority'), $filters['dir'] ?? 'asc')->orderBy('treatment_plan_items.id')
            ->paginate($filters['per_page'] ?? 25, ['treatment_plan_items.id', 'treatment_plan_items.plan_id', 'treatment_plan_items.clinic_service_id', 'treatment_plan_items.estimated_fee',
                'treatment_plan_items.currency_code', 'treatment_plan_items.priority', 'treatment_plan_items.status', 's.code as service_code', 's.display_name as service_name'])
            ->appends($filters);
        $permissions = $this->access->permissions($request->user(), $branch);
        $open = $this->patientIsOpen($branch, $planRow->patient_id);
        $codes = $this->policy->mayViewTeeth($request->user(), $branch)
            ? $this->teeth->codes((int) $branch->clinic_id, array_values(array_map(static fn ($i): int => (int) $i->id, $page->items()))) : [];
        foreach ($page->items() as $item) {
            $item->setAttribute('tooth_codes', $codes[$item->id] ?? null);
        }

        return response()->json(array_merge($page->toArray(), ['abilities' => ['create' => in_array(Permission::CREATE_TREATMENT_PLAN_ITEMS, $permissions, true)
            && $open && $planRow->status === TreatmentPlanStatus::Draft && $this->planPolicy->isPrimaryDentist($request->user(), $branch, $planRow->primary_dentist_id)]]));
    }

    /** Choices for adding an item: the patient's open diagnoses (with diagnoses view), active services with their current prices, active currencies. */
    public function options(Request $request, string $clinic, ClinicBranch $branch, int $plan): JsonResponse
    {
        $user = $request->user();
        $this->policy->authorize($user, $branch, 'create');
        $planRow = $this->service->plan($user, $branch, $plan);
        $today = now('UTC')->toDateString();
        $diagnoses = $this->policy->mayViewDiagnoses($user, $branch)
            ? DB::table('diagnoses as d')->join('diagnosis_codes as c', 'c.code', '=', 'd.diagnosis_code')
                ->where(['d.clinic_id' => $planRow->clinic_id, 'd.branch_id' => $planRow->branch_id, 'd.patient_id' => $planRow->patient_id])
                ->whereIn('d.status', ['provisional', 'confirmed'])->orderBy('d.id')->get(['d.id', 'd.status', 'd.tooth_id', 'c.english_name'])
            : [];
        $services = DB::table('clinic_services')->where(['clinic_id' => $planRow->clinic_id, 'is_active' => 1])->orderBy('code')->get(['id', 'code', 'display_name']);
        $prices = DB::table('clinic_service_prices')->where(['clinic_id' => $planRow->clinic_id, 'is_active' => 1])->where('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $today))->get(['clinic_service_id', 'currency_code', 'unit_price']);
        $usedCurrency = DB::table('treatment_plan_items')->where(['clinic_id' => $planRow->clinic_id, 'plan_id' => $planRow->id])->where('status', '!=', 'cancelled')->value('currency_code');

        return response()->json(['diagnoses' => $diagnoses, 'services' => $services->map(fn ($s) => (array) $s + ['prices' => $prices->where('clinic_service_id', $s->id)
            ->map(fn ($p) => ['currency_code' => $p->currency_code, 'unit_price' => $p->unit_price])->values()->all()])->values(),
            'currencies' => DB::table('currencies')->where('is_active', 1)->orderBy('code')->get(['code', 'minor_units']), 'plan_currency' => $usedCurrency,
            'teeth' => $this->policy->mayViewTeeth($user, $branch) ? $this->teeth->catalog((int) $branch->clinic_id) : [],
            'can_add_teeth' => $this->policy->mayViewTeeth($user, $branch) && in_array(Permission::CREATE_TREATMENT_PLAN_ITEM_TEETH, $this->access->permissions($user, $branch), true)]);
    }

    public function show(Request $request, string $clinic, ClinicBranch $branch, int $plan, int $item): JsonResponse
    {
        $user = $request->user();
        $planRow = $this->service->plan($user, $branch, $plan);
        $row = $this->service->detail($user, $branch, $plan, $item);
        $permissions = $this->access->permissions($user, $branch);
        $has = fn (string $permission): bool => in_array($permission, $permissions, true);
        $open = $this->patientIsOpen($branch, $planRow->patient_id);
        $dentist = $this->planPolicy->isPrimaryDentist($user, $branch, $planRow->primary_dentist_id);
        $service = DB::table('clinic_services')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->clinic_service_id])->first(['code', 'display_name']);
        $row->setAttribute('service_code', $service?->code);
        $row->setAttribute('service_name', $service?->display_name);
        if ($this->policy->mayViewDiagnoses($user, $branch)) {
            $row->setAttribute('diagnosis', DB::table('diagnoses as d')->join('diagnosis_codes as c', 'c.code', '=', 'd.diagnosis_code')
                ->where(['d.clinic_id' => $branch->clinic_id, 'd.id' => $row->diagnosis_id])->first(['d.id', 'd.status', 'c.english_name']));
        }
        $editable = $has(Permission::UPDATE_TREATMENT_PLAN_ITEMS) && $open && $dentist && $planRow->status === TreatmentPlanStatus::Draft && $row->status === TreatmentPlanItemStatus::Proposed;
        $seesTeeth = $has(Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH);
        $row->setAttribute('teeth_list', $seesTeeth ? $this->teeth->teethOf((int) $branch->clinic_id, (int) $row->id) : null);
        $row->setAttribute('abilities', [
            'update' => $editable,
            'teeth' => $editable && $seesTeeth && ($has(Permission::CREATE_TREATMENT_PLAN_ITEM_TEETH) || $has(Permission::UPDATE_TREATMENT_PLAN_ITEM_TEETH)),
            'complete' => $has(Permission::PROGRESS_TREATMENT_PLAN_ITEMS) && $open && $dentist && $planRow->status === TreatmentPlanStatus::InProgress && $row->status === TreatmentPlanItemStatus::Accepted,
            'cancel' => $has(Permission::CANCEL_TREATMENT_PLAN_ITEMS) && $row->status->isOpen() && ! $this->service->hasLiveProcedure($row)
                && in_array($planRow->status, [TreatmentPlanStatus::Draft, TreatmentPlanStatus::Proposed, TreatmentPlanStatus::Accepted, TreatmentPlanStatus::InProgress], true),
        ]);

        return response()->json($row)->header('Cache-Control', 'private, no-store');
    }

    /** The teeth of one visible item (needs tooth view). */
    public function teeth(Request $request, string $clinic, ClinicBranch $branch, int $plan, int $item): JsonResponse
    {
        $this->policy->authorizeTeeth($request->user(), $branch, false, false);
        $row = $this->service->visible($request->user(), $branch, $plan)->findOrFail($item);

        return response()->json(['data' => $this->teeth->teethOf((int) $branch->clinic_id, (int) $row->id)])->header('Cache-Control', 'private, no-store');
    }

    public function write(TreatmentPlanItemRequest $request, string $clinic, ClinicBranch $branch, int $plan, ?int $item = null): JsonResponse
    {
        $actor = $request->user();
        $action = $request->action();
        $row = match ($action) {
            'create' => $this->service->create($actor, $branch, $plan, $request->validated()),
            'update' => $this->service->update($actor, $branch, $plan, (int) $item, $request->validated()),
            default => $this->service->act($actor, $branch, $plan, $action, (int) $item),
        };

        return response()->json($row->only(['id', 'status', 'plan_id']), $action === 'create' ? 201 : 200);
    }

    private function patientIsOpen(ClinicBranch $branch, int $patientId): bool
    {
        $status = DB::table('patients')->where(['clinic_id' => $branch->clinic_id, 'id' => $patientId])->value('status');

        return ! in_array($status, [PatientStatus::Deceased->value, PatientStatus::Merged->value], true);
    }
}
