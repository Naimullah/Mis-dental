<?php

namespace App\Http\Controllers\Platform\Dentists;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveDentistSpecialtiesRequest;
use App\Models\Clinics\Clinic;
use App\Services\Clinics\DentistSpecialties;
use Illuminate\Http\RedirectResponse;

/** Table 110. One write: the dentist's full list of specialties. */
class DentistSpecialtyController extends Controller
{
    public function update(SaveDentistSpecialtiesRequest $request, Clinic $clinic, int $dentist, DentistSpecialties $specialties): RedirectResponse
    {
        $ids = array_values(array_map(intval(...), $request->validated('specialty_ids')));
        $specialties->sync($request->user(), $clinic, $dentist, $ids);

        return back();
    }
}
