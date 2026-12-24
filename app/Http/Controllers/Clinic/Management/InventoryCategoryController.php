<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryCategoryRequest;
use App\Models\Clinics\Clinic;
use App\Policies\InventoryCategoryPolicy;
use App\Services\Finance\InventoryCategories;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryCategoryController extends Controller
{
    public function __construct(private readonly InventoryCategories $categories, private readonly InventoryCategoryPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $this->policy->authorize($request->user(), $clinic, 'view');
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['all', 'active', 'inactive', 'archived'], true) ? $status : 'all',
            'sort' => in_array($sort, ['code', 'name', 'is_active'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        return Inertia::render('clinic/inventory-categories/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user(), $clinic),
            'locales' => DB::table('clinic_supported_locales as supported')->join('locales', 'locales.code', '=', 'supported.locale_code')
                ->where('supported.clinic_id', $clinic->id)->where('supported.is_enabled', true)->orderBy('locales.code')
                ->get(['locales.code', 'locales.native_name']),
            'categories' => $this->categories->listing($request->user(), $clinic, $filters['q'], $filters['status'], $filters['sort'], $filters['dir']),
        ]);
    }

    public function store(InventoryCategoryRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->categories->create($request->user(), $clinic, $request->validated('code'), $request->validated('name'), $request->validated('translations') ?? []);

        return back();
    }

    public function update(InventoryCategoryRequest $request, Clinic $clinic, int $category): RedirectResponse
    {
        $this->categories->update($request->user(), $clinic, $category, $request->validated('code'), $request->validated('name'), $request->validated('translations') ?? []);

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $category): RedirectResponse
    {
        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $this->categories->setActive($request->user(), $clinic, $category, $active);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $category): RedirectResponse
    {
        $this->categories->archive($request->user(), $clinic, $category);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $category): RedirectResponse
    {
        $this->categories->restore($request->user(), $clinic, $category);

        return back();
    }
}
