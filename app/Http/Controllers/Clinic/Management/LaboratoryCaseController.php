<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\LaboratoryCaseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\LaboratoryCaseRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Laboratory\LaboratoryCase;
use App\Policies\LaboratoryCaseEventPolicy;
use App\Policies\LaboratoryCaseItemPolicy;
use App\Policies\LaboratoryCasePolicy;
use App\Policies\LaboratoryCaseToothPolicy;
use App\Services\Laboratory\LaboratoryCases;
use App\Services\Laboratory\LaboratoryCaseTeeth;
use App\Support\SafeText;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class LaboratoryCaseController extends Controller
{
    public function __construct(private readonly LaboratoryCases $cases, private readonly LaboratoryCasePolicy $policy) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): Response
    {
        $actor = $request->user();
        $query = $this->cases->visible($actor, $branch);
        $zone = $this->cases->zone($branch);
        $can = fn (string $action): bool => $this->policy->allows($actor, $branch, $action);
        $mayNotes = $can('notes');

        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $positive = fn (string $key): string => (string) (filter_var($request->query($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, LaboratoryCaseStatus::values(), true) ? $status : 'all',
            'laboratory' => $positive('laboratory'),
            'dentist' => $positive('dentist'),
            'sort' => in_array($sort, ['case_no', 'status', 'expected_back_at', 'created_at'], true) ? $sort : 'created_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query->join('patients', fn ($join) => $join->on('patients.clinic_id', '=', 'laboratory_cases.clinic_id')->on('patients.id', '=', 'laboratory_cases.patient_id'));
        if ($filters['status'] !== 'all') {
            $query->where('laboratory_cases.status', $filters['status']);
        }
        if ($filters['laboratory'] !== '') {
            $query->where('laboratory_cases.laboratory_id', (int) $filters['laboratory']);
        }
        if ($filters['dentist'] !== '') {
            $query->where('laboratory_cases.dentist_id', (int) $filters['dentist']);
        }
        if ($filters['q'] !== '') {
            $like = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(laboratory_cases.case_no) LIKE ? ESCAPE '!' OR lower(patients.first_name) LIKE ? ESCAPE '!' OR lower(patients.last_name) LIKE ? ESCAPE '!' OR lower(patients.patient_no) LIKE ? ESCAPE '!')",
                [$like, $like, $like, $like]);
        }

        $local = fn (?CarbonInterface $value, string $format = 'Y-m-d H:i'): ?string => $value?->copy()->setTimezone($zone)->format($format);
        $page = $query->orderBy('laboratory_cases.'.$filters['sort'], $filters['dir'])->orderBy('laboratory_cases.id', $filters['dir'])
            ->paginate(25, ['laboratory_cases.*', 'patients.patient_no', 'patients.first_name', 'patients.last_name', 'patients.status as patient_status'])
            ->appends($filters);
        $originals = LaboratoryCase::query()->where('clinic_id', $branch->clinic_id)
            ->whereIn('id', $page->getCollection()->pluck('remake_of_case_id')->filter()->all())->pluck('case_no', 'id');
        $toothPolicy = app(LaboratoryCaseToothPolicy::class);
        $seesTeeth = $toothPolicy->allows($actor, $branch, 'view');
        $teeth = app(LaboratoryCaseTeeth::class);
        $chosen = $seesTeeth ? $teeth->ids((int) $branch->clinic_id, array_values($page->getCollection()->map(fn (LaboratoryCase $case) => (int) $case->id)->all())) : [];
        $page->through(fn (LaboratoryCase $case): array => [
            ...($seesTeeth ? ['tooth_ids' => $chosen[$case->id] ?? []] : []),
            'id' => $case->id, 'case_no' => $case->case_no, 'patient_id' => $case->patient_id,
            'patient_no' => $case->getAttribute('patient_no'),
            'patient_name' => trim($case->getAttribute('first_name').' '.$case->getAttribute('last_name')),
            'patient_closed' => in_array($case->getAttribute('patient_status'), ['deceased', 'merged'], true),
            'dentist_id' => $case->dentist_id, 'laboratory_id' => $case->laboratory_id, 'plan_item_id' => $case->plan_item_id,
            'work_type' => $case->work_type, 'material_specification' => $case->material_specification, 'shade_code' => $case->shade_code,
            'authored_locale_code' => $case->authored_locale_code, 'status' => $case->status->value,
            'sent_at' => $local($case->sent_at), 'received_at' => $local($case->received_at),
            'expected_back_at' => $local($case->expected_back_at, 'Y-m-d\TH:i'),
            'remake_of' => $case->remake_of_case_id === null ? null : $originals->get($case->remake_of_case_id),
            ...($mayNotes ? ['notes' => $case->notes] : []),
        ]);

        $clinicId = (int) $branch->clinic_id;
        $used = fn (string $column) => DB::table('laboratory_cases')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->id])->select($column);
        $today = Carbon::now($zone)->format('Y-m-d');
        $dentists = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')->where('d.clinic_id', $clinicId)
            ->select(['d.id', 'e.first_name', 'e.last_name'])
            ->selectRaw("CASE WHEN d.professional_status = 'active' AND EXISTS (SELECT 1 FROM dentist_branch_assignments a
                WHERE a.dentist_id = d.id AND a.branch_id = ? AND a.status = 'active' AND a.starts_on <= ?
                AND (a.ends_on IS NULL OR a.ends_on >= ?)) THEN 1 ELSE 0 END AS selectable", [$branch->id, $today, $today])
            ->orderBy('e.last_name')->orderBy('e.first_name')->orderBy('d.id')->get();
        $usedDentists = $used('dentist_id')->pluck('dentist_id')->map(fn ($id) => (int) $id)->all();
        $laboratories = DB::table('dental_laboratories')->where('clinic_id', $clinicId)
            ->where(fn ($match) => $match->whereIn('id', $used('laboratory_id'))
                ->orWhere(fn ($active) => $active->where('status', 'active')->whereNull('deleted_at')))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'status', 'deleted_at']);

        return Inertia::render('clinic/laboratory-cases/index', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name, 'time_zone' => $zone],
            'base' => route('clinic.laboratory-cases.index', [$clinicId, $branch->id], false),
            'filters' => $filters,
            'cases' => $page,
            'teeth' => $seesTeeth ? $teeth->catalog($clinicId) : [],
            'dentists' => $dentists->filter(fn (object $row): bool => (bool) $row->selectable || in_array((int) $row->id, $usedDentists, true))
                ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => trim($row->first_name.' '.$row->last_name), 'selectable' => (bool) $row->selectable])->values(),
            'laboratories' => $laboratories->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name,
                'selectable' => $row->status === 'active' && $row->deleted_at === null]),
            'locales' => DB::table('locales')->where('is_active', true)->orderBy('code')->get(['code', 'english_name', 'native_name'])
                ->map(fn (object $row): array => ['code' => $row->code, 'name' => $row->native_name ?: $row->english_name]),
            'abilities' => ['create' => $can('create'), 'update' => $can('update'), 'notes' => $mayNotes, 'planItems' => $can('plan_items'),
                'items' => app(LaboratoryCaseItemPolicy::class)->allows($actor, $branch, 'view'),
                'history' => app(LaboratoryCaseEventPolicy::class)->allows($actor, $branch, 'view'),
                'teeth' => $seesTeeth,
                'addTeeth' => $toothPolicy->allows($actor, $branch, 'create'),
                'removeTeeth' => $toothPolicy->allows($actor, $branch, 'update')],
        ]);
    }

    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'patient_id' => ['nullable', 'integer', 'min:1']]);

        return response()->json($this->cases->options($request->user(), $branch, trim($data['q'] ?? ''),
            isset($data['patient_id']) ? (int) $data['patient_id'] : null))->header('Cache-Control', 'private, no-store');
    }

    public function store(LaboratoryCaseRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->cases->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(LaboratoryCaseRequest $request, string $clinic, ClinicBranch $branch, int $case): RedirectResponse
    {
        $this->cases->update($request->user(), $branch, $case, $request->validated());

        return back(303);
    }

    public function act(Request $request, string $clinic, ClinicBranch $branch, int $case): RedirectResponse
    {
        $note = $this->note($request);
        $this->cases->act($request->user(), $branch, $case, (string) $request->route('action'), $note);

        return back(303);
    }

    public function remake(Request $request, string $clinic, ClinicBranch $branch, int $case): RedirectResponse
    {
        if (is_string($request->input('case_no'))) {
            $request->merge(['case_no' => strtoupper(trim($request->input('case_no')))]);
        }
        $data = $request->validate(['case_no' => LaboratoryCaseRequest::caseNo()],
            ['case_no.regex' => __('Use up to 40 letters, digits, hyphens, underscores, dots or slashes.')]);
        $this->cases->remake($request->user(), $branch, $case, $data['case_no'], $this->note($request));

        return back(303);
    }

    private function note(Request $request): ?string
    {
        if (is_string($request->input('note'))) {
            $note = SafeText::normalize($request->input('note'));
            $request->merge(['note' => $note === '' ? null : $note]);
        }

        return $request->validate(['note' => LaboratoryCaseRequest::historyNote()])['note'] ?? null;
    }
}
