<?php

namespace App\Http\Controllers\Medicines;

use App\Http\Controllers\Controller;
use App\Http\Requests\Medicines\MedicineRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Medicines\Medicine;
use App\Policies\MedicinePolicy;
use App\Services\Medicines\MedicineCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class MedicineController extends Controller
{
    public function index(Request $request, MedicinePolicy $policy): Response|JsonResponse
    {
        $can = $policy->abilities($request->user());
        abort_unless($can['view'], 403);

        return $this->listing($request, route('platform.master-data.medicines.index', [], false), $can);
    }

    public function branch(Request $request, string $clinic, ClinicBranch $branch): Response|JsonResponse
    {
        return $this->listing($request, route('clinic.medicines.index', [$clinic, $branch], false), []);
    }

    /** @param array<string,bool> $can */
    private function listing(Request $request, string $path, array $can): Response|JsonResponse
    {
        $platform = $can !== [];
        $filters = $request->validate([
            'q' => 'nullable|string|max:180',
            'status' => ['nullable', Rule::in($platform ? ['active', 'inactive', 'archived'] : ['active'])],
            'sort' => 'nullable|in:name,code,newest', 'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        $query = Medicine::query();
        $status = $platform ? ($filters['status'] ?? '') : 'active';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== '') {
            $query->where('is_active', $status === 'active');
        }
        if (($filters['q'] ?? '') !== '') {
            $query->where(fn ($q) => $q->whereRaw('instr(lower(code), lower(?)) > 0', [$filters['q']])
                ->orWhereRaw('instr(lower(generic_name), lower(?)) > 0', [$filters['q']]));
        }
        $sort = $filters['sort'] ?? 'name';
        $page = $query->orderBy(['name' => 'generic_name', 'code' => 'code', 'newest' => 'id'][$sort], $sort === 'newest' ? 'desc' : 'asc')
            ->orderBy('code')->paginate(10, $platform ? ['*'] : ['id', 'code', 'generic_name']);
        if ($request->isMethod('POST') || ($request->expectsJson() && ! $request->inertia())) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        return Inertia::render('medicines/index', ['initial' => $page, 'path' => $path, 'abilities' => $can, 'filters' => $filters]);
    }

    public function write(MedicineRequest $request, MedicineCatalog $catalog, ?int $medicine = null): JsonResponse
    {
        $row = $catalog->change($request->user(), $request->action(), $medicine, $request->validated());

        return response()->json(['id' => $row->id], $request->action() === 'create' ? 201 : 200);
    }
}
