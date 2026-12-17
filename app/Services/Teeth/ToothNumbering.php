<?php

namespace App\Services\Teeth;

use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Teeth\ToothNumberMapping;
use Illuminate\Database\Eloquent\Collection;

class ToothNumbering
{
    public const DEFAULT = 'fdi';

    /** @return Collection<int, ToothNumberingSystem> */
    public function activeSystems(string $locale): Collection
    {
        return ToothNumberingSystem::query()
            ->whereIn('code', $this->completeSystemCodes())
            ->where('is_active', true)
            ->orderBy('code')
            ->select(['code', 'name'])
            ->withLocalizedName($locale)
            ->get();
    }

    /** @return list<string> */
    public function completeSystemCodes(): array
    {
        return ToothNumberMapping::query()
            ->groupBy('numbering_system_code')
            ->havingRaw('count(*) = (select count(*) from teeth)')
            ->pluck('numbering_system_code')
            ->all();
    }
}
