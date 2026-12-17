<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientCommunicationMethodRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientAccessJournal;
use App\Services\Patients\PatientCommunicationMethodService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PatientCommunicationMethodController extends Controller
{
    public function __construct(
        private readonly PatientCommunicationMethodService $methods,
        private readonly PatientAccessJournal $journal,
    ) {}

    public function store(PatientCommunicationMethodRequest $request, string $clinic, ClinicBranch $branch, int $patient): RedirectResponse
    {
        return $this->write($branch, $patient, fn () => $this->methods->create($request->user(), $branch, $patient, $request->validated()));
    }

    public function update(PatientCommunicationMethodRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $method): RedirectResponse
    {
        return $this->write($branch, $patient, fn () => $this->methods->update($request->user(), $branch, $patient, $method, $request->validated()));
    }

    public function destroy(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $method): RedirectResponse
    {
        return $this->write($branch, $patient, fn () => $this->methods->remove($request->user(), $branch, $patient, $method));
    }

    public function restore(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $method): RedirectResponse
    {
        return $this->write($branch, $patient, fn () => $this->methods->restore($request->user(), $branch, $patient, $method));
    }

    /** The change, its access journal event and the signed record are committed together or not at all. */
    private function write(ClinicBranch $branch, int $patient, \Closure $change): RedirectResponse
    {
        DB::transaction(function () use ($branch, $patient, $change): void {
            $change();
            try {
                $this->journal->record((int) $branch->clinic_id, (int) $branch->id, $patient, PatientAccessAction::PatientDemographicsUpdated, PatientAccessResult::Allowed);
            } catch (Throwable $exception) {
                Log::error('An allowed patient access could not be recorded.', [
                    'clinic_id' => (int) $branch->clinic_id,
                    'action' => PatientAccessAction::PatientDemographicsUpdated->value,
                    'exception' => $exception::class,
                ]);
                throw ValidationException::withMessages([
                    'request' => __('Patient access could not be recorded, so the request was not completed. Try again.'),
                ]);
            }
        }, 3);

        return to_route('clinic.patients.show', [$branch->clinic_id, $branch->getKey(), $patient]);
    }
}
