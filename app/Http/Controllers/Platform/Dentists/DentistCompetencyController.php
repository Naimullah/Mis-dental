<?php

namespace App\Http\Controllers\Platform\Dentists;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveDentistCompetenciesRequest;
use App\Models\Clinics\Clinic;
use App\Services\Clinics\DentistServiceCompetencies;
use Illuminate\Http\RedirectResponse;

/** Table 111. One write: the dentist's full list of competencies. */
class DentistCompetencyController extends Controller
{
    public function update(SaveDentistCompetenciesRequest $request, Clinic $clinic, int $dentist, DentistServiceCompetencies $competencies): RedirectResponse
    {
        $ids = array_values(array_map(intval(...), $request->validated('service_ids')));
        $competencies->sync($request->user(), $clinic, $dentist, $ids);

        return back();
    }
}
