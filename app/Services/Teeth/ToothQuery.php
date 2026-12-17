<?php

namespace App\Services\Teeth;

use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberMapping;
use App\Models\Teeth\ToothTranslation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ToothQuery
{
    public function paginate(array $filters, string $locale, bool $canManageTranslations): LengthAwarePaginator
    {
        $query = Tooth::query()->addSelect([
            'display_code' => ToothNumberMapping::query()
                ->select('display_code')
                ->whereColumn('tooth_id', 'teeth.id')
                ->where('numbering_system_code', $filters['numbering']),
            'localized_name' => ToothTranslation::query()
                ->select('display_name')
                ->whereColumn('tooth_id', 'teeth.id')
                ->where('locale_code', $locale),
        ]);

        if ($canManageTranslations) {
            $query->with('translations:tooth_id,locale_code,display_name');
        }

        if ($filters['dentition'] !== '') {
            $query->where('dentition_type', $filters['dentition']);
        }

        if ($filters['q'] !== '') {
            $term = strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->where(fn ($match) => $match
                ->whereRaw("tooth_code LIKE ? ESCAPE '!'", ["%{$term}%"])
                ->orWhereRaw("LOWER(tooth_name) LIKE ? ESCAPE '!'", ["%{$term}%"]));
        }

        return $query->orderBy($filters['sort'], $filters['direction'])
            ->orderBy('id')
            ->paginate($filters['per_page'])
            ->appends($filters);
    }
}
