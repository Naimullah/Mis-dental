<?php

namespace App\Services\Genders;

use App\Models\Genders\Gender;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class GenderQuery
{
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'sort' => ['sometimes', Rule::in(['code', 'english_name', 'is_active'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'state' => ['sometimes', Rule::in(['all', 'active', 'inactive'])],
            'per_page' => ['sometimes', Rule::in([10, 25, 50])],
        ]) + ['q' => '', 'sort' => 'code', 'direction' => 'asc', 'state' => 'all', 'per_page' => 25];
    }

    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = Gender::query()->select(['code', 'english_name', 'is_active']);
        if (($search = trim((string) $filters['q'])) !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($matches) => $matches->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(english_name) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['state'] !== 'all') {
            $query->where('is_active', $filters['state'] === 'active');
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('code')
            ->paginate((int) $filters['per_page'])->appends($filters);
    }
}
