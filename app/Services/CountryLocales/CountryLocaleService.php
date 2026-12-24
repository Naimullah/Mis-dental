<?php

namespace App\Services\CountryLocales;

use App\Models\Countries\Country;
use App\Models\Localization\Locale;
use App\Models\Users\User;
use App\Policies\CountryLocalePolicy;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * P01.04 languages used in a country. At most one default per country; links can be
 * added, removed and (un)marked default. Countries and locales themselves are never changed. Every call checks the
 * actor's permission (view to list, create to add, update to default or remove) and writes an audit record with the old
 * and new default flag, in the same transaction.
 */
class CountryLocaleService
{
    public function __construct(private readonly CountryLocalePolicy $policy) {}

    /**
     * Every country language link, one page: country and language names, the language's direction and state, and the default flag.
     *
     * @param  array<string, mixed>  $filters  Validated by CountryLocaleController.
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function list(User $actor, array $filters): LengthAwarePaginator
    {
        $this->policy->authorize($actor, 'view');
        $query = DB::table('country_locales as cl')
            ->join('countries as c', 'c.iso2', '=', 'cl.country_code')
            ->join('locales as l', 'l.code', '=', 'cl.locale_code')
            ->select(['cl.country_code', 'c.english_name as country_name', 'c.is_active as country_active', 'cl.locale_code', 'l.english_name as locale_name',
                'l.text_direction', 'l.is_active as locale_active', 'cl.is_default']);
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $search) => $search->whereRaw("cl.country_code LIKE ? ESCAPE '!'", [$like])->orWhereRaw("c.english_name LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("cl.locale_code LIKE ? ESCAPE '!'", [$like])->orWhereRaw("l.english_name LIKE ? ESCAPE '!'", [$like]));
        }
        if (($filters['locale'] ?? '') !== '') {
            $query->where('cl.locale_code', $filters['locale']);
        }
        match ($filters['default'] ?? 'all') {
            'yes' => $query->where('cl.is_default', true),
            'no' => $query->where('cl.is_default', false),
            default => null,
        };
        $direction = ($filters['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        match ($filters['sort'] ?? 'country') {
            'locale' => $query->orderBy('cl.locale_code', $direction),
            'default' => $query->orderBy('cl.is_default', $direction),
            default => $query->orderBy('cl.country_code', $direction),
        };

        return $query->orderBy('cl.country_code')->orderBy('cl.locale_code')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString()
            ->through(fn (\stdClass $row): object => (object) array_merge((array) $row, [
                'country_active' => (bool) $row->country_active, 'locale_active' => (bool) $row->locale_active, 'is_default' => (bool) $row->is_default,
            ]));
    }

    /**
     * Data for the Countries page "Languages" dialog, or null when the country does not exist.
     *
     * @return array{country: array{iso2: string, english_name: string, is_active: bool}, links: list<array<string, mixed>>, available: list<array<string, string>>}|null
     */
    public function panel(mixed $iso2): ?array
    {
        if (! is_string($iso2) || preg_match('/\A[A-Z]{2}\z/', $iso2) !== 1) {
            return null;
        }

        $country = Country::query()->find($iso2);
        if ($country === null) {
            return null;
        }

        $links = DB::table('country_locales')
            ->join('locales', 'locales.code', '=', 'country_locales.locale_code')
            ->where('country_locales.country_code', $iso2)
            ->orderByDesc('country_locales.is_default')
            ->orderBy('locales.code')
            ->get(['locales.code', 'locales.english_name', 'locales.text_direction', 'locales.is_active', 'country_locales.is_default'])
            ->map(fn (object $row): array => [
                'code' => $row->code,
                'english_name' => $row->english_name,
                'text_direction' => $row->text_direction,
                'is_default' => (bool) $row->is_default,
                'is_active' => (bool) $row->is_active,
            ])
            ->all();

        // Only enabled languages can be newly linked.
        $available = Locale::query()
            ->where('is_active', true)
            ->whereNotIn('code', array_column($links, 'code'))
            ->orderBy('code')
            ->get(['code', 'english_name'])
            ->map(fn (Locale $locale): array => ['code' => $locale->code, 'english_name' => $locale->english_name])
            ->all();

        return [
            'country' => ['iso2' => $country->iso2, 'english_name' => $country->english_name, 'is_active' => $country->is_active],
            'links' => array_values($links),
            'available' => array_values($available),
        ];
    }

    public function add(User $actor, Country $country, Locale $locale, bool $isDefault): void
    {
        $this->policy->authorize($actor, 'create');
        try {
            DB::transaction(function () use ($country, $locale, $isDefault): void {
                $this->lockCountry($country);

                if (! $locale->is_active) {
                    throw ValidationException::withMessages([
                        'locale_code' => __('Only enabled languages can be linked to a country.'),
                    ]);
                }

                if ($this->link($country, $locale)->exists()) {
                    throw ValidationException::withMessages([
                        'locale_code' => __('This language is already linked to the country.'),
                    ]);
                }

                if ($isDefault) {
                    $this->clearDefaults($country, $locale);
                }

                DB::table('country_locales')->insert([
                    'country_code' => $country->iso2,
                    'locale_code' => $locale->code,
                    'is_default' => $isDefault,
                ]);
                $this->audit($country, $locale->code, 'added', [null, $isDefault ? '1' : '0']);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'locale_code' => __('This language is already linked to the country.'),
            ]);
        }
    }

    public function setDefault(User $actor, Country $country, Locale $locale, bool $isDefault): void
    {
        $this->policy->authorize($actor, 'update');
        DB::transaction(function () use ($country, $locale, $isDefault): void {
            $this->lockCountry($country);
            $this->assertLinked($country, $locale);

            if ($isDefault && ! $locale->is_active) {
                throw ValidationException::withMessages([
                    'is_default' => __('A disabled language cannot be the default for a country.'),
                ]);
            }

            if ($isDefault) {
                $this->clearDefaults($country, $locale);
            }

            if ((bool) $this->link($country, $locale)->value('is_default') !== $isDefault) {
                $this->link($country, $locale)->update(['is_default' => $isDefault]);
                $this->audit($country, $locale->code, $isDefault ? 'default_set' : 'default_unset', $isDefault ? ['0', '1'] : ['1', '0']);
            }
        });
    }

    public function remove(User $actor, Country $country, Locale $locale): void
    {
        $this->policy->authorize($actor, 'update');
        DB::transaction(function () use ($country, $locale): void {
            $this->lockCountry($country);
            $this->assertLinked($country, $locale);
            $was = (bool) $this->link($country, $locale)->value('is_default');
            $this->link($country, $locale)->delete();
            $this->audit($country, $locale->code, 'removed', [$was ? '1' : '0', null]);
        });
    }

    private function link(Country $country, Locale $locale): Builder
    {
        return DB::table('country_locales')
            ->where('country_code', $country->iso2)
            ->where('locale_code', $locale->code);
    }

    private function clearDefaults(Country $country, Locale $keep): void
    {
        $others = DB::table('country_locales')
            ->where('country_code', $country->iso2)
            ->where('locale_code', '!=', $keep->code)
            ->where('is_default', true);

        foreach ((clone $others)->pluck('locale_code') as $code) {
            $this->audit($country, $code, 'default_unset', ['1', '0']);
        }

        $others->update(['is_default' => false]);
    }

    /** @param array{0: ?string, 1: ?string} $flag The default flag before and after, as 0 or 1. */
    private function audit(Country $country, string $locale, string $event, array $flag): void
    {
        app(MasterDataAudit::class)->record('country_locale', $event, "{$country->iso2}:{$locale}", ['is_default' => $flag]);
    }

    /** Serialises default changes for one country. */
    private function lockCountry(Country $country): void
    {
        Country::query()->whereKey($country->iso2)->lockForUpdate()->firstOrFail();
    }

    private function assertLinked(Country $country, Locale $locale): void
    {
        if (! $this->link($country, $locale)->exists()) {
            throw new NotFoundHttpException;
        }
    }
}
