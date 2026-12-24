<?php

namespace App\Services\Clinics;

use App\Enums\ClinicAddressType;
use App\Models\Clinics\ClinicAddress;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ClinicAddressQuery
{
    public const SORTS = ['created_at', 'address_type', 'country_code', 'locality_name'];

    /** @return array{q: string, type: string, country: string, clinic: int|string, sort: string, dir: 'asc'|'desc', per_page: int} */
    public function filters(Request $request): array
    {
        $search = $request->query('q');
        $type = $request->query('type');
        $country = $request->query('country');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'type' => is_string($type) && ($parsedType = ClinicAddressType::tryFrom($type)) !== null ? $parsedType->value : '',
            'country' => is_string($country) && preg_match('/\A[A-Z]{2}\z/', $country) ? $country : '',
            'clinic' => filter_var($request->query('clinic'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'locality_name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50], true) ? $size : 25,
        ];
    }

    /**
     * @param  array{q: string, type: string, country: string, clinic: int|string, sort: string, dir: 'asc'|'desc', per_page: int}  $filters
     * @return LengthAwarePaginator<int, ClinicAddress>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = ClinicAddress::query()->with(['clinic:id,name,status', 'administrativeArea:id,canonical_name']);
        foreach (['clinic' => 'clinic_id', 'country' => 'country_code', 'type' => 'address_type'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }

        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $where) => $where
                ->whereRaw("LOWER(locality_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(street_address) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(postal_code) LIKE ? ESCAPE '!'", [$term]));
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'])->appends($filters);
    }
}
