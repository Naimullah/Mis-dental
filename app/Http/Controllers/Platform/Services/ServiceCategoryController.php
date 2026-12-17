<?php

namespace App\Http\Controllers\Platform\Services;

use App\Http\Controllers\Controller;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Services\ServiceCategory;
use App\Services\ServiceCatalog\ServiceCategories;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Table 41: the service category catalog. There is no delete. */
class ServiceCategoryController extends Controller
{
    public function index(Request $request, ServiceCategories $categories): Response
    {
        $filters = $categories->filters($request);
        $canManageTranslations = $request->user()->can(Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS);

        return Inertia::render('platform/master-data/service-categories/index', [
            'filters' => $filters,
            'categories' => $categories->paginate($filters, $canManageTranslations),
            'canManageTranslations' => $canManageTranslations,
            'translationLocales' => $canManageTranslations
                ? Locale::query()->orderBy('english_name')->get(['code', 'english_name', 'native_name', 'is_active'])
                : [],
            'parentOptions' => ServiceCategory::query()->orderBy('name')->orderBy('id')->get(['id', 'code', 'name', 'is_active']),
            'canManage' => $request->user()->can(Permission::MANAGE_SERVICE_CATEGORIES),
        ]);
    }

    public function store(Request $request, ServiceCategories $categories): RedirectResponse
    {
        $input = $this->input($request, ['code' => ['bail', 'required', 'string', 'max:40', SafeText::rule()]]);
        $categories->create($request->user(), $input['code'], $input['name'], $this->parentId($input));

        return back();
    }

    public function update(Request $request, int $category, ServiceCategories $categories): RedirectResponse
    {
        $input = $this->input($request, ['code' => ['missing']]);
        $categories->update($request->user(), $category, $input['name'], $this->parentId($input));

        return back();
    }

    public function status(Request $request, int $category, ServiceCategories $categories): RedirectResponse
    {
        $request->validate(['is_active' => ['required', 'boolean'], 'code' => ['missing'], 'name' => ['missing']]);
        $categories->setActive($request->user(), $category, $request->boolean('is_active'));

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
            'name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'parent_id' => ['present', 'nullable', 'integer'],
            'id' => ['missing'],
            'is_active' => ['missing'],
        ], [], [
            'code' => mb_strtolower(__('Code')), 'name' => mb_strtolower(__('Name')),
            'parent_id' => mb_strtolower(__('Parent category')),
        ])->validate();
    }

    private function parentId(array $input): ?int
    {
        return blank($input['parent_id']) ? null : (int) $input['parent_id'];
    }
}
