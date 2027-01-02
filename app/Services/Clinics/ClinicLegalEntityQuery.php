<?php

namespace App\Services\Clinics;

use App\Enums\ClinicLegalEntityStatus as Status;
use App\Models\LegalEntities\ClinicLegalEntity;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ClinicLegalEntityQuery
{
    /** @return array{q: string, status: string, country: string, clinic: int|string, sort: string, dir: 'asc'|'desc', per_page: int} */
    public function filters(Request $request): array
    {
        $search = $request->query('q');
        $status = $request->query('status');
        $country = $request->query('country');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'status' => is_string($status) ? Status::tryFrom($status)->value ?? '' : '',
            'country' => is_string($country) && preg_match('/\A[A-Z]{2}\z/', $country) ? $country : '',
            'clinic' => filter_var($request->query('clinic'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '',
            'sort' => in_array($sort, ['legal_name', 'country_code', 'registration_status', 'registered_at'], true) ? $sort : 'legal_name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50], true) ? $size : 25,
        ];
    }

    /**
     * @param  array{q: string, status: string, country: string, clinic: int|string, sort: string, dir: 'asc'|'desc', per_page: int}  $filters
     * @return LengthAwarePaginator<int, non-empty-array<string, mixed>>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = ClinicLegalEntity::query()->with('clinic:id,name,status');
        foreach (['clinic' => 'clinic_id', 'country' => 'country_code', 'status' => 'registration_status'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }

        if ($filters['q'] !== '') {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $where) => $where
                ->whereRaw("LOWER(legal_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(registration_number) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }

        // Only whether an identifier is stored leaves the database; the ciphertext is never selected.
        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->select(['id', 'clinic_id', 'country_code', 'legal_name', 'registration_number', 'registration_status', 'registered_at'])
            ->selectRaw('CASE WHEN tax_identifier_encrypted IS NULL THEN 0 ELSE 1 END AS has_tax_identifier')
            ->paginate($filters['per_page'])->through(fn (ClinicLegalEntity $entity): array => [
                ...$entity->toArray(),
                'has_tax_identifier' => (bool) $entity->getAttribute('has_tax_identifier'),
            ])->appends($filters);
    }
}
