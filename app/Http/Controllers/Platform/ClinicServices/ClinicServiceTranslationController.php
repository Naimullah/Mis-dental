<?php

namespace App\Http\Controllers\Platform\ClinicServices;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveServiceTranslationRequest;
use App\Models\Clinics\Clinic;
use App\Services\ServiceCatalog\ClinicServiceTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Table 46. The fields and limits are those of catalog service translations. */
class ClinicServiceTranslationController extends Controller
{
    public function update(SaveServiceTranslationRequest $request, Clinic $clinic, int $clinicService, string $locale, ClinicServiceTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $clinic, $clinicService, $locale,
            $request->validated('display_name'), $request->validated('description'));

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $clinicService, string $locale, ClinicServiceTranslations $translations): RedirectResponse
    {
        $translations->remove($request->user(), $clinic, $clinicService, $locale);

        return back();
    }
}
