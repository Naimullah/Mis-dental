<?php

namespace App\Http\Controllers\Platform\Localization;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveCatalogTranslationsRequest;
use App\Models\Countries\Country;
use App\Models\Currencies\Currency;
use App\Services\CatalogTranslations\CatalogTranslations;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class CatalogTranslationController extends Controller
{
    public function country(SaveCatalogTranslationsRequest $request, Country $country, CatalogTranslations $translations): RedirectResponse
    {
        $translations->update($country, $request->input('translations'), $request->input('expected'));

        return $this->saved($country->english_name);
    }

    public function currency(SaveCatalogTranslationsRequest $request, Currency $currency, CatalogTranslations $translations): RedirectResponse
    {
        $translations->update($currency, $request->input('translations'), $request->input('expected'));

        return $this->saved($currency->english_name);
    }

    private function saved(string $name): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Translations for :name saved.', ['name' => $name])]);

        return back();
    }
}
