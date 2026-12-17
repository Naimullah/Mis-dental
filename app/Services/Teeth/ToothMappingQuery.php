<?php

namespace App\Services\Teeth;

use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberMapping;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Read-only list of teeth for the mapping page; search also matches any system's display code. */
class ToothMappingQuery
{
    /**
     * @param  array{q: string, dentition: string, sort: string, direction: string, per_page: int}  $filters
     * @return LengthAwarePaginator<int, Tooth>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = Tooth::query();

        if ($filters['dentition'] !== '') {
            $query->where('dentition_type', $filters['dentition']);
        }

        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("tooth_code LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(tooth_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereIn('id', ToothNumberMapping::query()->select('tooth_id')->whereRaw("LOWER(display_code) LIKE ? ESCAPE '!'", [$term])));
        }

        return $query->orderBy($filters['sort'], $filters['direction'])
            ->orderBy('id')
            ->paginate($filters['per_page'])
            ->appends($filters);
    }
}
