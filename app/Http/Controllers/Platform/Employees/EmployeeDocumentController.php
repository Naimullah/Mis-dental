<?php

namespace App\Http\Controllers\Platform\Employees;

use App\Enums\ClinicStatus;
use App\Enums\EmployeeDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveEmployeeDocumentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Services\Clinics\EmployeeDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Table 106 employee documents. Delete archives; nothing is removed. */
class EmployeeDocumentController extends Controller
{
    public function __construct(private readonly EmployeeDocuments $documents) {}

    public function index(Request $request, Clinic $clinic, int $employee): Response
    {
        $record = Employee::query()->where('clinic_id', $clinic->id)->findOrFail($employee);
        $type = $request->query('type');
        $filters = [
            'type' => is_string($type) && EmployeeDocumentType::tryFrom($type) !== null ? $type : '',
            'state' => $request->query('state') === 'archived' ? 'archived' : 'active',
            'direction' => $request->query('direction') === 'asc' ? 'asc' : 'desc',
        ];
        $employeesUrl = route('platform.tenants.clinics.employees.index', $clinic, false);

        return Inertia::render('platform/tenants/clinics/employees/documents', [
            'clinic' => $clinic->only(['id', 'name']),
            'employee' => $record->only(['id', 'employee_no', 'first_name', 'last_name', 'status']),
            'employeesUrl' => $employeesUrl,
            'documentsUrl' => "{$employeesUrl}/{$record->id}/documents",
            'filters' => $filters,
            'documents' => $this->documents->paginate($record, $filters),
            'types' => array_map(fn (EmployeeDocumentType $case): array => ['value' => $case->value, 'label' => $case->label()], EmployeeDocumentType::cases()),
            'maxKilobytes' => EmployeeDocuments::MAX_KILOBYTES,
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_EMPLOYEE_DOCUMENTS),
        ]);
    }

    public function store(SaveEmployeeDocumentRequest $request, Clinic $clinic, int $employee): RedirectResponse
    {
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $this->documents->upload($request->user(), $clinic, $employee, EmployeeDocumentType::from($request->validated('document_type')), $file);

        return back();
    }

    public function update(SaveEmployeeDocumentRequest $request, Clinic $clinic, int $employee, int $document): RedirectResponse
    {
        $this->documents->changeType($request->user(), $clinic, $employee, $document, EmployeeDocumentType::from($request->validated('document_type')));

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $employee, int $document): RedirectResponse
    {
        $this->documents->archive($request->user(), $clinic, $employee, $document);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $employee, int $document): RedirectResponse
    {
        $this->documents->restore($request->user(), $clinic, $employee, $document);

        return back();
    }

    public function download(Request $request, Clinic $clinic, int $employee, int $document): StreamedResponse
    {
        return $this->documents->download($request->user(), $clinic, $employee, $document);
    }
}
