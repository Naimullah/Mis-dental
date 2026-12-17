<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveClinicTranslationRequest;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Services\Clinics\ClinicTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClinicTranslationController extends Controller
{
    public function update(SaveClinicTranslationRequest $request, Clinic $clinic, Locale $locale, ClinicTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $clinic, $locale, $request->validated());

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, Locale $locale, ClinicTranslations $translations): RedirectResponse
    {
        $translations->remove($request->user(), $clinic, $locale);

        return back();
    }
}
