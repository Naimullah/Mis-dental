<?php

namespace App\Http\Controllers\Platform\ToothStatusCodes;

use App\Http\Controllers\Controller;
use App\Http\Requests\ToothStatusCodes\ToothStatusCodeRequest;
use App\Models\ToothStatusCodes\ToothStatusCode;
use App\Services\ToothStatusCodes\ToothStatusCodeCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ToothStatusCodeController extends Controller
{
    /** JSON for API calls; the Inertia page for the browser. Search matches the code or the English name. */
    public function index(Request $request): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'status' => [Rule::in(['all', 'active', 'inactive', 'pending_review', 'archived'])],
            'sort' => [Rule::in(['code', 'english_name', 'status'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = ToothStatusCode::query();
        match ($filters['status'] ?? 'all') {
            'archived' => $query->onlyTrashed(),
            'active' => $query->where('is_active', 1),
            'inactive' => $query->where('is_active', 0),
            'pending_review' => $this->reviewed($query, false),
            default => null,
        };
        $this->search($query, $filters['q'] ?? '');
        $sort = $filters['sort'] ?? 'code';

        $codes = $query->orderBy($sort === 'status' ? 'is_active' : $sort, $filters['dir'] ?? 'asc')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'code', 'english_name', 'is_active', 'deleted_at'])->appends($filters);
        $reviewed = (array) config('tooth-status-codes.reviewed_labels', []);
        $codes->getCollection()->transform(function (ToothStatusCode $row) use ($reviewed): ToothStatusCode {
            $row->setAttribute('reviewed', ($reviewed[$row->code] ?? null) === $row->english_name);
            $row->setAttribute('protected', in_array($row->code, ToothStatusCode::PROTECTED_CODES, true));

            return $row;
        });

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($codes)->header('Cache-Control', 'private, no-store');
        }

        $abilities = [];
        foreach (['create', 'update', 'delete', 'restore'] as $ability) {
            $abilities[$ability] = $request->user()->can($ability, ToothStatusCode::class);
        }

        return Inertia::render('tooth-status-codes/index', [
            'codes' => $codes,
            'base' => $request->getPathInfo(),
            'filters' => $filters,
            'abilities' => $abilities,
        ]);
    }

    /** Reviewed, active, unarchived codes only: a label whose review is removed or whose text changes leaves clinical use. */
    public function branchIndex(Request $request, string $clinic, string $branch): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'sort' => [Rule::in(['code', 'english_name'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->reviewed(ToothStatusCode::query()->where('is_active', 1), true);
        $this->search($query, $filters['q'] ?? '');

        return response()->json($query->orderBy($filters['sort'] ?? 'english_name', $filters['dir'] ?? 'asc')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'code', 'english_name'])->appends($filters))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(ToothStatusCodeRequest $request, ToothStatusCodeCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), null, $request->validated());

        return back(303);
    }

    public function update(ToothStatusCodeRequest $request, int $tooth_status, ToothStatusCodeCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), $tooth_status, $request->validated());

        return back(303);
    }

    public function destroy(Request $request, int $tooth_status, ToothStatusCodeCatalog $catalog): RedirectResponse
    {
        $catalog->archive($request->user(), $tooth_status);

        return back(303);
    }

    public function restore(Request $request, int $tooth_status, ToothStatusCodeCatalog $catalog): RedirectResponse
    {
        $catalog->restore($request->user(), $tooth_status);

        return back(303);
    }

    /**
     * @param  Builder<ToothStatusCode>  $query
     * @return Builder<ToothStatusCode>
     */
    private function reviewed(Builder $query, bool $in): Builder
    {
        $pairs = (array) config('tooth-status-codes.reviewed_labels', []);
        $match = function (Builder $allowed) use ($pairs): void {
            $allowed->whereRaw('1 = 0');
            foreach ($pairs as $code => $name) {
                $allowed->orWhere(fn (Builder $pair) => $pair->where('code', $code)->where('english_name', $name));
            }
        };

        return $in ? $query->where($match) : $query->whereNot($match);
    }

    /**
     * @param  Builder<ToothStatusCode>  $query
     */
    private function search(Builder $query, string $term): void
    {
        $term = trim($term);
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(code LIKE ? ESCAPE '!' OR english_name LIKE ? ESCAPE '!')", [$like, $like]);
        }
    }
}
