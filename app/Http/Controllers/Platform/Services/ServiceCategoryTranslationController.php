<?php

namespace App\Http\Controllers\Platform\Services;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveServiceCategoryTranslationRequest;
use App\Models\Localization\Locale;
use App\Models\Services\ServiceCategory;
use App\Services\ServiceCatalog\ServiceCategoryTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ServiceCategoryTranslationController extends Controller
{
    public function update(SaveServiceCategoryTranslationRequest $request, ServiceCategory $category, Locale $locale, ServiceCategoryTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $category, $locale, $request->validated('display_name'));

        return back();
    }

    public function destroy(Request $request, ServiceCategory $category, Locale $locale, ServiceCategoryTranslations $translations): RedirectResponse
    {
        $translations->remove($request->user(), $category, $locale);

        return back();
    }
}
