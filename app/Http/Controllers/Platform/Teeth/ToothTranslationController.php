<?php

namespace App\Http\Controllers\Platform\Teeth;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveToothTranslationRequest;
use App\Models\Localization\Locale;
use App\Models\Teeth\Tooth;
use App\Services\Teeth\DentalCatalogTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ToothTranslationController extends Controller
{
    public function update(SaveToothTranslationRequest $request, Tooth $tooth, Locale $locale, DentalCatalogTranslations $translations): RedirectResponse
    {
        $translations->save($tooth, $locale, $request->validated('display_name'), $request->user(), $request->has('expected_name') ? (string) $request->input('expected_name') : null);

        return back();
    }

    public function destroy(Request $request, Tooth $tooth, Locale $locale, DentalCatalogTranslations $translations): RedirectResponse
    {
        $translations->remove($tooth, $locale, $request->user());

        return back();
    }
}
