<?php

namespace App\Http\Controllers\Medicines;

use App\Http\Controllers\Controller;
use App\Http\Requests\Medicines\MedicineIngredientRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Ingredients\Ingredient;
use App\Models\Medicines\Medicine;
use Illuminate\Support\Facades\DB;
use App\Policies\MedicineIngredientPolicy;
use App\Services\Medicines\MedicineIngredientCatalog;
use App\Support\SafeText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class MedicineIngredientController extends Controller
{
    public function index(Request $request, MedicineIngredientPolicy $policy): Response|JsonResponse
    {
        $can = $policy->abilities($request->user());
        abort_unless($can['view'], 403);

        return $this->listing($request, route('platform.master-data.medicine-ingredients.index', [], false), $can);
    }

    public function branch(Request $request, string $clinic, ClinicBranch $branch): Response|JsonResponse
    {
        return $this->listing($request, route('clinic.medicine-ingredients.index', [$clinic, $branch], false), []);
    }

    /** @param array<string,bool> $abilities */
    private function listing(Request $request, string $path, array $abilities): Response|JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:180',
            'status' => ['nullable', Rule::in($abilities ? ['current', 'removed'] : ['current'])],
            'sort' => 'nullable|in:medicine,ingredient', 'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        $query = DB::table('medicine_ingredients as l')
            ->join('medicines as m', 'm.id', '=', 'l.medicine_id')
            ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
            ->select('l.medicine_id', 'l.ingredient_id', 'm.code', 'm.generic_name', 'i.name');
        $query->whereNull('l.deleted_at', 'and', ($filters['status'] ?? '') === 'removed');
        if ($abilities) {
            $query->addSelect('l.deleted_at')
                ->selectRaw('(m.is_active = 1 AND m.deleted_at IS NULL AND i.deleted_at IS NULL) AS eligible')
                ->selectSub(DB::table('audit_logs')->selectRaw('count(*)')->where('entity_type', 'medicine_ingredient')
                    ->whereRaw("entity_id = l.medicine_id || ':' || l.ingredient_id"), 'revision');
        } else {
            $query->where('m.is_active', true)->whereNull('m.deleted_at')->whereNull('i.deleted_at');
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereRaw("instr(lower(m.code || ' ' || m.generic_name || ' ' || i.name), lower(?)) > 0",
                [SafeText::normalize($filters['q'])]);
        }
        if (($filters['sort'] ?? '') === 'ingredient') {
            $query->orderBy('i.name');
        }
        $initial = $query->orderBy('m.generic_name')->orderBy('m.code')->orderBy('i.name')->paginate(10);
        if ($abilities) {
            foreach ($initial->items() as $row) {
                $row->version = MedicineIngredientCatalog::version($row->medicine_id, $row->ingredient_id, $row->deleted_at, $row->revision);
                unset($row->revision);
            }
        }
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($initial);
        }
        $medicines = ($abilities['create'] ?? false)
            ? Medicine::where('is_active', true)->orderBy('generic_name')->get(['id', 'generic_name', 'code']) : [];
        $ingredients = ($abilities['create'] ?? false) ? Ingredient::orderBy('name')->get(['id', 'name']) : [];

        return Inertia::render('medicine-ingredients/index', compact('initial', 'filters', 'path', 'abilities', 'medicines', 'ingredients'));
    }

    public function write(MedicineIngredientRequest $request, MedicineIngredientCatalog $catalog): JsonResponse
    {
        $catalog->change($request->user(), $request->action(),
            (int) ($request->route('medicine') ?? $request->validated('medicine_id')),
            (int) ($request->route('ingredient') ?? $request->validated('ingredient_id')),
            $request->validated('version'), $request->validated('replacement_id'));

        return response()->json(['ok' => true], $request->action() === 'create' ? 201 : 200);
    }
}
