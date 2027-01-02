<?php

namespace App\Http\Controllers\Platform\Teeth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListTeethRequest;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Services\Teeth\ToothNumbering;
use App\Services\Teeth\ToothQuery;
use Inertia\Inertia;
use Inertia\Response;

class ToothController extends Controller
{
    public function index(ListTeethRequest $request, ToothQuery $query, ToothNumbering $numbering): Response
    {
        $systems = $numbering->activeSystems(app()->getLocale());
        $requested = $request->validated('numbering');
        $system = $systems->contains('code', $requested) ? $requested : ToothNumbering::DEFAULT;
        $canManageTranslations = $request->user()->can(Permission::MANAGE_TOOTH_TRANSLATIONS);
        $filters = [
            'q' => $request->validated('q') ?? '',
            'dentition' => $request->validated('dentition') ?? '',
            'sort' => $request->validated('sort') ?? 'tooth_code',
            'direction' => $request->validated('direction') ?? 'asc',
            'per_page' => (int) ($request->validated('per_page') ?? 25),
            'numbering' => $system,
        ];

        $manage = $request->user()->can(Permission::MANAGE_TEETH);
        $missing = [];
        if ($manage) {
            $codes = \Illuminate\Support\Facades\DB::table('teeth')->pluck('tooth_code')->all();
            foreach (range(1, 8) as $q) {
                foreach (range(1, $q <= 4 ? 8 : 5) as $p) {
                    if (! in_array("$q$p", $codes, true)) {
                        $missing[] = "$q$p";
                    }
                }
            }
        }

        return Inertia::render('platform/master-data/teeth/index', [
            'canMaintain' => $manage, 'missing' => $missing,
            'teeth' => $query->paginate($filters, app()->getLocale(), $canManageTranslations),
            'filters' => $filters,
            'numberingSystems' => $systems,
            'canManageTranslations' => $canManageTranslations,
            'translationLocales' => $canManageTranslations
                ? Locale::query()->orderBy('english_name')->get(['code', 'english_name', 'native_name', 'is_active'])
                : [],
        ]);
    }
}
