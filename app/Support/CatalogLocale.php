<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CatalogLocale
{
    /** @return list<string> */
    public static function chain(string $locale): array
    {
        $default = (string) config('app.fallback_locale', 'en');

        return array_values(array_unique([$locale, explode('-', $locale)[0], $default, explode('-', $default)[0]]));
    }

    /** @template T of \Illuminate\Database\Eloquent\Model
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public static function preferred($query, string $locale)
    {
        $chain = self::chain($locale);
        $query->whereIn('locale_code', $chain)
            ->whereIn('locale_code', DB::table('locales')->select('code')->where('is_active', true));
        foreach ($chain as $code) {
            $query->orderByRaw('CASE WHEN locale_code = ? THEN 0 ELSE 1 END', [$code]);
        }

        return $query->limit(1);
    }
}
