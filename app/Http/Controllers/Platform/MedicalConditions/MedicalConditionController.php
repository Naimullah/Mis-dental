<?php

namespace App\Http\Controllers\Platform\MedicalConditions;

use App\Http\Controllers\Controller;
use App\Http\Requests\MedicalConditions\MedicalConditionRequest;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\MedicalConditions\MedicalConditionTranslation;
use App\Services\MedicalConditions\MedicalConditionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class MedicalConditionController extends Controller
{
    public function index(Request $request): JsonResponse|Response
    {
        $branch = $request->routeIs('clinic.medical-conditions.*');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => [Rule::in($branch ? ['active'] : ['active', 'inactive', 'archived', 'all'])],
            'sort' => [Rule::in(['code', 'name'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = MedicalCondition::query();
        $status = $filters['status'] ?? ($branch ? 'active' : 'all');
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        if ($branch) {
            // Withdraw a label from clinical use if its review is removed or its text changes.
            $query->where(function ($allowed): void {
                $allowed->whereRaw('1 = 0');
                foreach (config('medical-conditions.reviewed_labels', []) as $code => $name) {
                    $allowed->orWhere(fn ($pair) => $pair->where('code', $code)->where('name', $name));
                }
            });
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(code LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!')", [$like, $like]);
        }

        $conditions = $query->orderBy($filters['sort'] ?? 'name', $filters['dir'] ?? 'asc')
            ->orderBy('id')->paginate($filters['per_page'] ?? 25, ['id', 'code', 'name', 'is_active'])->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($conditions);
        }

        $abilities = [];
        foreach (['create', 'update', 'delete', 'restore'] as $ability) {
            $abilities[$ability] = ! $branch && $request->user()->can($ability, MedicalCondition::class);
        }

        return Inertia::render('medical-conditions/index', [
            'conditions' => $conditions,
            'base' => $request->getPathInfo(),
            'filters' => $filters,
            'branch' => $branch,
            'abilities' => $abilities,
            'protectedCodes' => $branch ? [] : MedicalCondition::PROTECTED_CODES,
            'translationAbilities' => [
                'view' => ! $branch && $request->user()->can('viewAny', MedicalConditionTranslation::class),
                'create' => ! $branch && $request->user()->can('create', MedicalConditionTranslation::class),
                'update' => ! $branch && $request->user()->can('update', MedicalConditionTranslation::class),
            ],
            'locales' => $branch ? [] : DB::table('locales')->where('is_active', true)->orderBy('code')
                ->get(['code', 'english_name', 'native_name', 'text_direction'])->all(),
        ]);
    }

    public function store(MedicalConditionRequest $request, MedicalConditionCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), null, $request->validated());

        return back(303);
    }

    public function update(MedicalConditionRequest $request, int $condition, MedicalConditionCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), $condition, $request->validated());

        return back(303);
    }

    public function destroy(Request $request, int $condition, MedicalConditionCatalog $catalog): RedirectResponse
    {
        $catalog->archive($request->user(), $condition);

        return back(303);
    }

    public function restore(Request $request, int $condition, MedicalConditionCatalog $catalog): RedirectResponse
    {
        $catalog->restore($request->user(), $condition);

        return back(303);
    }
}
