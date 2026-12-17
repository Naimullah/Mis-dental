<?php

namespace App\Http\Controllers\Platform\Services;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveServiceTranslationRequest;
use App\Models\Localization\Locale;
use App\Models\Services\Service;
use App\Services\ServiceCatalog\ServiceTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ServiceTranslationController extends Controller
{
    public function update(SaveServiceTranslationRequest $request, Service $service, Locale $locale, ServiceTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $service, $locale, $request->validated('display_name'), $request->validated('description'));

        return back();
    }

    public function destroy(Request $request, Service $service, Locale $locale, ServiceTranslations $translations): RedirectResponse
    {
        $translations->remove($request->user(), $service, $locale);

        return back();
    }
}
