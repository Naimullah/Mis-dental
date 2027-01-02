<?php

namespace App\Http\Controllers\Ingredients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ingredients\IngredientRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Ingredients\Ingredient;
use App\Policies\IngredientPolicy;
use App\Services\Ingredients\IngredientCatalog;
use App\Support\SafeText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class IngredientController extends Controller
{
    public function index(Request $request, IngredientPolicy $policy): Response|JsonResponse
    {
        $can = $policy->abilities($request->user());
        abort_unless($can['view'], 403);

        return $this->listing($request, route('platform.master-data.ingredients.index', [], false), $can);
    }

    public function branch(Request $request, string $clinic, ClinicBranch $branch): Response|JsonResponse
    {
        return $this->listing($request, route('clinic.ingredients.index', [$clinic, $branch], false), []);
    }

    /** @param array<string,bool> $abilities */
    private function listing(Request $request, string $path, array $abilities): Response|JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:180',
            'status' => ['nullable', Rule::in($abilities ? ['current', 'archived'] : ['current'])],
            'sort' => 'nullable|in:name,descending,newest', 'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        $query = Ingredient::query();
        if ($abilities && ($filters['status'] ?? '') === 'archived') {
            $query->onlyTrashed();
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereRaw('instr(lower(name), lower(?)) > 0', [SafeText::normalize($filters['q'])]);
        }
        $sort = $filters['sort'] ?? 'name';
        $query->orderBy($sort === 'newest' ? 'id' : 'name', $sort === 'name' ? 'asc' : 'desc');
        $initial = $query->paginate(10, $abilities ? ['id', 'name', 'deleted_at'] : ['id', 'name']);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($initial);
        }

        return Inertia::render('ingredients/index', compact('initial', 'filters', 'path', 'abilities'));
    }

    public function write(IngredientRequest $request, IngredientCatalog $catalog, ?int $ingredient = null): JsonResponse
    {
        $row = $catalog->change($request->user(), $request->action(), $ingredient, $request->validated('name'));

        return response()->json(['id' => $row->id], $request->action() === 'create' ? 201 : 200);
    }
}
