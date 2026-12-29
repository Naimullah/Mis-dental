<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\LaboratoryServiceRequest;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryService;
use App\Models\Laboratory\LaboratoryServiceTranslation;
use App\Policies\LaboratoryServicePolicy;
use App\Policies\LaboratoryServiceTranslationPolicy;
use App\Services\Laboratory\LaboratoryServices;
use App\Services\Laboratory\LaboratoryServiceTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class LaboratoryServiceController extends Controller
{
    public function __construct(private readonly LaboratoryServices $services, private readonly LaboratoryServicePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $create = $this->policy->allows($actor, $clinic, 'create');
        $update = $this->policy->allows($actor, $clinic, 'update');
        $q = $request->query('q');
        $status = $request->query('status');
        $currency = $request->query('currency');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['active', 'inactive', 'archived'], true) ? $status : 'all',
            'laboratory' => (string) (filter_var($request->query('laboratory'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: ''),
            'currency' => is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) ? $currency : '',
            'sort' => in_array($sort, ['code', 'name', 'default_price'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $fields = ['id', 'laboratory_id', 'code', 'name', 'default_price', 'currency_code', 'is_active'];
        $table = 'laboratory_service_catalog';
        $query = LaboratoryService::where("$table.clinic_id", $clinic->id)
            ->select(array_map(fn (string $field): string => "$table.$field", [...$fields, 'deleted_at']));
        $translationAbilities = app(LaboratoryServiceTranslationPolicy::class)->abilities($actor, $clinic);
        $canTranslate = $translationAbilities['view'];
        $shownName = "$table.name";
        if ($canTranslate) {
            $shownName = LaboratoryServiceTranslation::joinDisplayName($query, $clinic, $table);
            $query->selectRaw(LaboratoryServiceTranslation::DESCRIPTION.' AS description');
        }
        $query->selectRaw("$shownName AS display_name");
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if ($filters['laboratory'] !== '') {
            $query->where('laboratory_id', (int) $filters['laboratory']);
        }
        if ($filters['currency'] !== '') {
            $query->where('currency_code', $filters['currency']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(laboratory_service_catalog.code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(laboratory_service_catalog.name) LIKE ? ESCAPE '!'", [$term])
                ->when($canTranslate, fn ($names) => $names->orWhereExists(fn ($found) => $found
                    ->from('laboratory_service_translations as found')->where('found.clinic_id', $clinic->id)
                    ->whereColumn('found.lab_service_id', 'laboratory_service_catalog.id')->whereNull('found.deleted_at')
                    ->whereRaw("lower(found.display_name) LIKE ? ESCAPE '!'", [$term]))));
        }

        $mine = fn () => DB::table('laboratory_service_catalog')->where('clinic_id', $clinic->id);
        $laboratories = DB::table('dental_laboratories')->where('clinic_id', $clinic->id)
            ->where(function ($match) use ($mine, $create): void {
                $match->whereIn('id', $mine()->select('laboratory_id'));
                if ($create) {
                    $match->orWhere(fn ($active) => $active->where('status', 'active')->whereNull('deleted_at'));
                }
            })
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'status', 'deleted_at'])
            ->map(fn (object $laboratory): array => ['id' => (int) $laboratory->id, 'name' => $laboratory->name,
                'selectable' => $laboratory->status === 'active' && $laboratory->deleted_at === null]);

        $column = ['code' => "$table.code", 'name' => DB::raw($shownName), 'default_price' => "$table.default_price"][$filters['sort']];
        $services = $query->orderBy($column, $filters['dir'])->orderBy("$table.id")->paginate(25)->appends($filters);
        $languages = $canTranslate ? LaboratoryServiceTranslations::languages($clinic->id)
            ->orderBy('locales.code')->get(['locales.code', 'locales.native_name', 'locales.text_direction']) : collect();
        $translations = $canTranslate ? DB::table('laboratory_service_translations')->where('clinic_id', $clinic->id)
            ->whereIn('lab_service_id', $services->getCollection()->modelKeys())->whereIn('locale_code', $languages->pluck('code'))
            ->get()->groupBy('lab_service_id') : collect();

        return Inertia::render('clinic/laboratory-services/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'abilities' => compact('create', 'update'),
            'filters' => $filters,
            'laboratories' => $laboratories,
            'currencies' => DB::table('currencies')->orderBy('code')
                ->where(fn ($match) => $match->where('is_active', true)->orWhereIn('code', $mine()->select('currency_code')))
                ->get(['code', 'minor_units', 'is_active'])
                ->map(fn (object $row): array => ['code' => $row->code, 'minor_units' => (int) $row->minor_units, 'selectable' => (bool) $row->is_active]),
            'translationAbilities' => $translationAbilities,
            'languages' => $languages,
            'services' => $services->through(fn (LaboratoryService $service) => [
                ...$service->only($fields),
                'display_name' => $service->getAttribute('display_name'),
                'description' => $canTranslate ? $service->getAttribute('description') : null,
                'translations' => $translations->get($service->id, collect())->map(fn ($row) => [
                    'locale_code' => $row->locale_code,
                    'state' => $row->deleted_at === null ? 'active' : 'archived',
                    'display_name' => $row->deleted_at === null ? $row->display_name : null,
                    'description' => $row->deleted_at === null ? $row->description : null,
                ])->values(),
                'archived' => $service->trashed(),
            ]),
        ]);
    }

    public function store(LaboratoryServiceRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->services->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(LaboratoryServiceRequest $request, Clinic $clinic, int $service): RedirectResponse
    {
        $this->services->update($request->user(), $clinic, $service, $request->validated());

        return back();
    }

    public function transition(Request $request, Clinic $clinic, int $service, string $action): RedirectResponse
    {
        $this->services->transition($request->user(), $clinic, $service, $action);

        return back();
    }

    public function archive(Request $request, Clinic $clinic, int $service): RedirectResponse
    {
        $this->services->archive($request->user(), $clinic, $service);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $service): RedirectResponse
    {
        $this->services->restore($request->user(), $clinic, $service);

        return back();
    }
}
