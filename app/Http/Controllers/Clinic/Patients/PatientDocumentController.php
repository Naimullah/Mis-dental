<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientDocumentRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as Page;

final class PatientDocumentController extends Controller
{
    public function __construct(private readonly PatientDocumentService $documents) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $patient): Page|JsonResponse
    {
        abort_if($request->query->count() !== 0, 422);
        $listing = $this->documents->listing($request->user(), $branch, $patient);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($listing);
        }
        Inertia::encryptHistory();

        return Inertia::render('clinic/patients/clinical-documents', [
            'initial' => $listing, 'profile' => route('clinic.patients.show', [$clinic, $branch, $patient], false),
            'path' => route('clinic.patients.clinical-documents.index', [$clinic, $branch, $patient], false),
        ]);
    }

    public function write(PatientDocumentRequest $request, string $clinic, ClinicBranch $branch, int $patient, ?int $document = null): JsonResponse
    {
        $id = $this->documents->write($request->user(), $branch, $patient, $request->action(), $document, $request->validated());

        return response()->json(['id' => $id], in_array($request->action(), ['mark-error', 'teeth'], true) ? 200 : 201);
    }

    public function download(PatientDocumentRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $document): Response
    {
        $file = $this->documents->download($request->user(), $branch, $patient, $document);

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
