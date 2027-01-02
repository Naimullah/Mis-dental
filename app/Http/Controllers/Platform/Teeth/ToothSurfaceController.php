<?php

namespace App\Http\Controllers\Platform\Teeth;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveToothTranslationRequest;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission as P;
use App\Models\Teeth\ToothSurface;
use App\Models\Teeth\ToothSurfaceTranslation;
use App\Services\Teeth\DentalCatalogTranslations;
use App\Services\Teeth\DentalCatalogWriter;
use App\Support\CatalogLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ToothSurfaceController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate(['q' => 'nullable|string|max:100', 'page' => 'integer|min:1',
            'sort' => 'in:name,code', 'dir' => 'in:asc,desc']);
        $translate = $request->user()->can(P::MANAGE_SURFACE_TRANSLATIONS);
        $localized = CatalogLocale::preferred(ToothSurfaceTranslation::query()->select('display_name')
            ->whereColumn('surface_id', 'tooth_surfaces.id'), app()->getLocale());
        $rows = ToothSurface::query()->addSelect(['localized_name' => $localized]);
        if ($translate) {
            $rows->with('translations:surface_id,locale_code,display_name');
        }
        if (($filters['q'] ?? '') !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $rows->where(fn ($q) => $q->whereRaw("lower(code) like ? escape '!'", [$term])
                ->orWhereRaw("lower(name) like ? escape '!'", [$term])
                ->orWhereHas('translations', fn ($t) => $t->whereIn('locale_code', Locale::where('is_active', true)->select('code'))
                    ->whereRaw("lower(display_name) like ? escape '!'", [$term])));
        }

        return Inertia::render('platform/master-data/tooth-surfaces/index', [
            'surfaces' => $rows->orderBy($filters['sort'] ?? 'code', $filters['dir'] ?? 'asc')->orderBy('id')->paginate(10)->appends($filters),
            'filters' => $filters,
            'create' => $request->user()->can(P::CREATE_TOOTH_SURFACES),
            'update' => $request->user()->can(P::UPDATE_TOOTH_SURFACES),
            'locales' => $translate ? Locale::orderBy('code')->get(['code', 'english_name', 'native_name', 'is_active']) : null,
        ]);
    }

    public function save(Request $request, DentalCatalogWriter $writer, ?ToothSurface $surface = null): RedirectResponse
    {
        $writer->surface($request->user(), $request->all(), $surface);

        return back();
    }

    public function translate(SaveToothTranslationRequest $request, ToothSurface $surface, Locale $locale, DentalCatalogTranslations $translations): RedirectResponse
    {
        if ($request->isMethod('DELETE')) {
            $translations->remove($surface, $locale, $request->user());
        } else {
            $translations->save($surface, $locale, $request->validated('display_name'), $request->user(), $request->has('expected_name') ? (string) $request->input('expected_name') : null);
        }

        return back();
    }
}
