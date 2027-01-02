<?php

namespace App\Http\Middleware;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientAccessJournal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Table 051: journals a refused profile view, editor opening or demographic update. It runs
 * outside the route's own checks and transactions, so the refusal is kept, and it never changes
 * the response. The journal stores nothing it cannot tie to the signed-in user's clinic.
 */
final class RecordRefusedPatientAccess
{
    private const ACTIONS = [
        'clinic.patients.show' => PatientAccessAction::PatientViewed,
        'clinic.patients.tooth-events.index' => PatientAccessAction::PatientViewed,
        'clinic.patients.edit' => PatientAccessAction::PatientEditorOpened,
        'clinic.patients.update' => PatientAccessAction::PatientDemographicsUpdated,
    ];

    public function __construct(private readonly PatientAccessJournal $journal) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $action = self::ACTIONS[(string) $request->route()?->getName()] ?? null;
        if ($action === null || $request->user() === null || ! $this->refused($response)) {
            return $response;
        }

        $branch = $request->route('branch');
        $this->journal->record(
            (int) $request->route('clinic'),
            (int) ($branch instanceof ClinicBranch ? $branch->getKey() : $branch),
            (int) $request->route('patient'),
            $action,
            PatientAccessResult::Denied,
        );

        return $response;
    }

    /** Not permitted, not visible to this branch, or closed for editing. Field errors are not refusals. */
    private function refused(Response $response): bool
    {
        if (in_array($response->getStatusCode(), [403, 404], true)) {
            return true;
        }
        $exception = $response->exception ?? null;

        return $exception instanceof ValidationException && array_key_exists('status', $exception->errors());
    }
}
