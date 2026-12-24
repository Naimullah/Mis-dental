<?php

namespace App\Http\Controllers\Platform\Localization;

use App\Http\Controllers\Controller;
use App\Http\Requests\CountryLocaleRequest;
use App\Models\Countries\Country;
use App\Models\Localization\Locale;
use App\Policies\CountryLocalePolicy;
use App\Services\CountryLocales\CountryLocaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** P01.04 / table 089: links between countries and the languages used there. */
class CountryLocaleController extends Controller
{
    public function __construct(private readonly CountryLocaleService $links, private readonly CountryLocalePolicy $policy) {}

    /** Every link, filtered, sorted and paged. */
    public function index(Request $request): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'string', 'max:20'],
            'default' => ['sometimes', Rule::in(['all', 'yes', 'no'])],
            'sort' => ['sometimes', Rule::in(['country', 'locale', 'default'])],
            'dir' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', Rule::in([10, 25, 50, 100])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $links = $this->links->list($request->user(), $filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($links)->header('Cache-Control', 'private, no-store');
        }

        $abilities = $this->policy->abilities($request->user());

        return Inertia::render('platform/master-data/country-languages/index', [
            'links' => $links,
            'filters' => $filters,
            'countries' => $abilities['create'] ? Country::query()->orderBy('iso2')->get(['iso2', 'english_name']) : [],
            'locales' => Locale::query()->orderBy('code')->get(['code', 'english_name', 'is_active']),
            'abilities' => $abilities,
            'writeBase' => '/platform/master-data/countries',
            'base' => route('platform.master-data.country-languages.index', [], false),
        ]);
    }

    public function store(CountryLocaleRequest $request, Country $country): RedirectResponse
    {
        $validated = $request->validated();
        $locale = Locale::query()->whereKey($validated['locale_code'])->firstOrFail();
        $this->links->add($request->user(), $country, $locale, filter_var($validated['is_default'], FILTER_VALIDATE_BOOLEAN));

        return $this->done(__('Language :code added to :country.', ['code' => $locale->code, 'country' => $country->iso2]));
    }

    public function updateDefault(CountryLocaleRequest $request, Country $country, Locale $locale): RedirectResponse
    {
        $isDefault = filter_var($request->validated('is_default'), FILTER_VALIDATE_BOOLEAN);

        $this->links->setDefault($request->user(), $country, $locale, $isDefault);

        return $this->done($isDefault
            ? __('Default language for :country set to :code.', ['country' => $country->iso2, 'code' => $locale->code])
            : __('Default language for :country cleared.', ['country' => $country->iso2]));
    }

    public function destroy(CountryLocaleRequest $request, Country $country, Locale $locale): RedirectResponse
    {
        $this->links->remove($request->user(), $country, $locale);

        return $this->done(__('Language :code removed from :country.', ['code' => $locale->code, 'country' => $country->iso2]));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
