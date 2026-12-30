<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\PatientCreditNoteStatus;
use App\Http\Requests\Finance\PatientCreditNoteRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Finance\PatientCreditNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientCreditNoteController
{
    public function __construct(private readonly PatientCreditNoteService $service) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:80', 'status' => ['nullable', Rule::in(PatientCreditNoteStatus::values())],
            'currency' => 'nullable|alpha:ascii|size:3', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'sort' => 'in:created_at,credit_note_no,amount,status', 'dir' => 'in:asc,desc', 'page' => 'integer|min:1',
            'invoice' => 'nullable|string|max:40',
        ]);
        $page = $this->service->listing($request->user(), $branch, $filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page['notes']);
        }
        $invoice = $page['can']['create'] && ($filters['invoice'] ?? '') !== ''
            ? $this->service->creditable($request->user(), $branch, $filters['invoice']) : null;

        return Inertia::render('clinic/patient-credit-notes/index', $page + [
            'invoice' => $invoice, 'url' => $request->url(), 'branchName' => $branch->name, 'filters' => $filters,
        ]);
    }

    public function store(PatientCreditNoteRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->service->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(PatientCreditNoteRequest $request, string $clinic, ClinicBranch $branch, int $note): RedirectResponse
    {
        $this->service->update($request->user(), $branch, $note, $request->validated());

        return back(303);
    }

    public function approve(PatientCreditNoteRequest $request, string $clinic, ClinicBranch $branch, int $note): RedirectResponse
    {
        $this->service->approve($request->user(), $branch, $note);

        return back(303);
    }

    public function post(PatientCreditNoteRequest $request, string $clinic, ClinicBranch $branch, int $note): RedirectResponse
    {
        $this->service->post($request->user(), $branch, $note);

        return back(303);
    }

    public function cancel(PatientCreditNoteRequest $request, string $clinic, ClinicBranch $branch, int $note): RedirectResponse
    {
        $this->service->cancel($request->user(), $branch, $note);

        return back(303);
    }
}
