<?php

namespace App\Http\Controllers\Platform\Services;

use App\Http\Controllers\Controller;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Services\ServiceCategory;
use App\Services\ServiceCatalog\Services;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Table 43: the service catalog. There is no delete. */
class ServiceController extends Controller
{
    public function index(Request $request, Services $services): Response
    {
        $filters = $services->filters($request);
        $canManageTranslations = $request->user()->can(Permission::MANAGE_SERVICE_TRANSLATIONS);

        return Inertia::render('platform/master-data/services/index', [
            'filters' => $filters,
            'services' => $services->paginate($filters, $canManageTranslations),
            'canManageTranslations' => $canManageTranslations,
            'translationLocales' => $canManageTranslations
                ? Locale::query()->orderBy('english_name')->get(['code', 'english_name', 'native_name', 'text_direction', 'is_active'])
                : [],
            'categoryOptions' => ServiceCategory::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'is_active']),
            'canManage' => $request->user()->can(Permission::MANAGE_SERVICES),
        ]);
    }

    public function store(Request $request, Services $services): RedirectResponse
    {
        $input = $this->input($request, ['code' => ['bail', 'required', 'string', 'max:40', SafeText::rule()]]);
        $services->create($request->user(), $input['code'], (int) $input['category_id'], $input['name'], $this->minutes($input));

        return back();
    }

    public function update(Request $request, int $service, Services $services): RedirectResponse
    {
        $input = $this->input($request, ['code' => ['missing']]);
        $services->update($request->user(), $service, (int) $input['category_id'], $input['name'], $this->minutes($input));

        return back();
    }

    public function status(Request $request, int $service, Services $services): RedirectResponse
    {
        $request->validate(['is_active' => ['required', 'boolean'], 'code' => ['missing'], 'name' => ['missing']]);
        $services->setActive($request->user(), $service, $request->boolean('is_active'));

        return back();
    }

    private function input(Request $request, array $code): array
    {
        $input = $request->all();
        foreach (['code', 'name'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = SafeText::normalize($input[$field]);
            }
        }

        return Validator::make($input, $code + [
            'category_id' => ['required', 'integer'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'default_duration_minutes' => ['present', 'nullable', 'integer', 'between:1,1440'],
            'id' => ['missing'],
            'is_active' => ['missing'],
        ], [], [
            'code' => mb_strtolower(__('Code')), 'category_id' => mb_strtolower(__('Category')),
            'name' => mb_strtolower(__('Name')),
            'default_duration_minutes' => mb_strtolower(__('Default duration (minutes)')),
        ])->validate();
    }

    private function minutes(array $input): ?int
    {
        return blank($input['default_duration_minutes']) ? null : (int) $input['default_duration_minutes'];
    }
}
