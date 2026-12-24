<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveSpecialtyTranslationsRequest;
use App\Http\Requests\SpecialtyRequest;
use App\Models\Specialties\Specialty;
use App\Policies\SpecialtyPolicy;
use App\Services\Specialties\SpecialtyService;
use App\Services\Specialties\SpecialtyTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Table 109 specialties. There is no delete: a specialty is deactivated. */
class SpecialtyController extends Controller
{
    public function __construct(private readonly SpecialtyService $specialties, private readonly SpecialtyPolicy $policy) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request->user(), 'view');

        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : 'all',
            'sort' => in_array($sort, ['code', 'name', 'is_active'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50, 100], true) ? $size : 25,
        ];

        $query = Specialty::query();
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['status'] !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }

        $page = $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'], ['id', 'code', 'name', 'is_active'])->withQueryString();
        $ids = collect($page->items())->pluck('id');
        $translations = DB::table('specialty_translations')->whereIn('specialty_id', $ids)->get()->groupBy('specialty_id');

        return Inertia::render('platform/master-data/specialties/index', [
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user()),
            'specialties' => $page,
            'specialtyTranslations' => $translations,
            'locales' => DB::table('locales')->where('is_active', true)->orderBy('code')->get(['code']),
        ]);
    }

    public function store(SpecialtyRequest $request): RedirectResponse
    {
        $this->specialties->create($request->validated());

        return $this->done(__('Specialty added.'));
    }

    public function update(SpecialtyRequest $request, int $specialty): RedirectResponse
    {
        $this->specialties->update($specialty, $request->validated());

        return $this->done(__('Specialty updated.'));
    }

    public function status(Request $request, int $specialty): RedirectResponse
    {
        $this->policy->authorize($request->user(), 'update');
        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $this->specialties->setActive($specialty, $active);

        return $this->done($active ? __('Specialty activated.') : __('Specialty deactivated.'));
    }

    public function translations(SaveSpecialtyTranslationsRequest $request, int $specialty, SpecialtyTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $specialty, $request->validated('translations'));

        return $this->done(__('Specialty translations saved.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
