<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\LaboratoryCaseItemRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryCaseItem;
use App\Models\Laboratory\LaboratoryServiceTranslation;
use App\Policies\LaboratoryCaseItemPolicy;
use App\Services\Laboratory\LaboratoryCaseItems;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class LaboratoryCaseItemController extends Controller
{
    public function __construct(private readonly LaboratoryCaseItems $items, private readonly LaboratoryCaseItemPolicy $policy) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $case): Response
    {
        $actor = $request->user();
        $record = $this->items->case($actor, $branch, $case);
        $editable = $this->items->editable($branch, $record);
        $clinicId = (int) $branch->clinic_id;

        $q = $request->query('q');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'show' => $request->query('show') === 'removed' ? 'removed' : 'current',
        ];
        $query = LaboratoryCaseItem::query()->where('laboratory_case_items.clinic_id', $clinicId)
            ->where('laboratory_case_items.case_id', $record->id)
            ->join('laboratory_service_catalog as s', fn ($join) => $join->on('s.clinic_id', '=', 'laboratory_case_items.clinic_id')
                ->on('s.id', '=', 'laboratory_case_items.lab_service_id'));
        // Anyone who sees a line sees its service name in their language.
        $owner = Clinic::query()->findOrFail($clinicId);
        $shownName = LaboratoryServiceTranslation::joinDisplayName($query, $owner, 's');
        if ($filters['show'] === 'removed') {
            $query->onlyTrashed();
        }
        if ($filters['q'] !== '') {
            $like = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower($shownName) LIKE ? ESCAPE '!' OR lower(s.name) LIKE ? ESCAPE '!' OR lower(s.code) LIKE ? ESCAPE '!' OR lower(laboratory_case_items.description) LIKE ? ESCAPE '!')",
                [$like, $like, $like, $like]);
        }

        $currencies = DB::table('currencies')->orderBy('code')->get(['code', 'minor_units', 'is_active']);
        $scales = $currencies->pluck('minor_units', 'code');
        $page = $query->orderBy('laboratory_case_items.id')
            ->select(['laboratory_case_items.*', 's.code as service_code', 's.laboratory_id as service_laboratory_id'])
            ->selectRaw("$shownName as service_name")
            ->paginate(25)
            ->appends($filters);

        $services = DB::table('laboratory_service_catalog as s')->where(['s.clinic_id' => $clinicId, 's.laboratory_id' => $record->laboratory_id,
            's.is_active' => true])->whereNull('s.deleted_at');
        $optionName = LaboratoryServiceTranslation::joinDisplayName($services, $owner, 's');
        $page->through(fn (LaboratoryCaseItem $item): array => [
            'id' => $item->id, 'lab_service_id' => $item->lab_service_id,
            'service_code' => $item->getAttribute('service_code'), 'service_name' => $item->getAttribute('service_name'),
            'restorable' => (int) $item->getAttribute('service_laboratory_id') === $record->laboratory_id,
            'description' => $item->description, 'quantity' => $item->quantity, 'quoted_unit_cost' => $item->quoted_unit_cost,
            'currency_code' => $item->currency_code,
            'total' => (string) $this->items->lineTotal($item, (int) $scales[$item->currency_code]),
        ]);

        return Inertia::render('clinic/laboratory-cases/items', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'case' => ['id' => $record->id, 'case_no' => $record->case_no, 'status' => $record->status->value,
                'laboratory' => DB::table('dental_laboratories')->where(['id' => $record->laboratory_id, 'clinic_id' => $clinicId])->value('name')],
            'casesUrl' => route('clinic.laboratory-cases.index', [$clinicId, $branch->id], false),
            'base' => route('clinic.laboratory-case-items.index', [$clinicId, $branch->id, $record->id], false),
            'filters' => $filters,
            'items' => $page,
            'totals' => $this->items->totals($record),
            'services' => $services->select(['s.id', 's.code', 's.default_price', 's.currency_code'])->selectRaw("$optionName as name")
                ->orderByRaw($optionName)->orderBy('s.id')->get(),
            'currencies' => $currencies->map(fn (object $row): array => ['code' => $row->code, 'selectable' => (bool) $row->is_active]),
            'editable' => $editable,
            'abilities' => ['create' => $this->policy->allows($actor, $branch, 'create'), 'update' => $this->policy->allows($actor, $branch, 'update')],
        ]);
    }

    public function store(LaboratoryCaseItemRequest $request, string $clinic, ClinicBranch $branch, int $case): RedirectResponse
    {
        $this->items->create($request->user(), $branch, $case, $request->validated());

        return back(303);
    }

    public function update(LaboratoryCaseItemRequest $request, string $clinic, ClinicBranch $branch, int $case, int $item): RedirectResponse
    {
        $this->items->update($request->user(), $branch, $case, $item, $request->validated());

        return back(303);
    }

    public function destroy(Request $request, string $clinic, ClinicBranch $branch, int $case, int $item): RedirectResponse
    {
        $this->items->remove($request->user(), $branch, $case, $item);

        return back(303);
    }

    public function restore(Request $request, string $clinic, ClinicBranch $branch, int $case, int $item): RedirectResponse
    {
        $this->items->restore($request->user(), $branch, $case, $item);

        return back(303);
    }
}
