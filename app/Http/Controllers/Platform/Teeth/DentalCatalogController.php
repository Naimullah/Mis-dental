<?php

namespace App\Http\Controllers\Platform\Teeth;

use App\Http\Controllers\Controller;
use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberingSystem;
use App\Services\Teeth\DentalCatalogWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DentalCatalogController extends Controller
{
    public function complete(Request $request, DentalCatalogWriter $writer): RedirectResponse
    {
        $writer->complete($request->user(), $request->all());

        return back();
    }

    public function rename(Request $request, Tooth $tooth, DentalCatalogWriter $writer): RedirectResponse
    {
        $writer->rename($request->user(), $tooth, $request->all());

        return back();
    }

    public function system(Request $request, DentalCatalogWriter $writer): RedirectResponse
    {
        $writer->system($request->user(), $request->all());

        return back();
    }

    public function map(Request $request, ToothNumberingSystem $system, DentalCatalogWriter $writer): RedirectResponse
    {
        $writer->map($request->user(), $system, $request->all());

        return back();
    }
}
