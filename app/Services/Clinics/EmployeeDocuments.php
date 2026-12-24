<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Enums\EmployeeDocumentType;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Employees\EmployeeDocument;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Table 106: upload, change the type of, archive, restore and download an employee's private files.
 * Every step is scoped to the clinic and employee and audited with ids only; the storage key is never logged.
 */
class EmployeeDocuments
{
    public const DISK = 'local';

    public const MAX_KILOBYTES = 2048;

    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * @param  array{type: string, state: string, direction: 'asc'|'desc'}  $filters
     * @return LengthAwarePaginator<array-key, covariant array<string, mixed>>
     */
    public function paginate(Employee $employee, array $filters): LengthAwarePaginator
    {
        $query = EmployeeDocument::query()->with('uploader:id,name')
            ->where('clinic_id', $employee->clinic_id)->where('employee_id', $employee->id);
        if ($filters['state'] === 'archived') {
            $query->onlyTrashed();
        }
        if ($filters['type'] !== '') {
            $query->where('document_type', $filters['type']);
        }

        return $query->orderBy('created_at', $filters['direction'])->orderBy('id', $filters['direction'])
            ->paginate(20)->withQueryString()
            ->through(fn (EmployeeDocument $document): array => [
                'id' => $document->id,
                'document_type' => $document->document_type->value,
                'mime_type' => $document->mime_type,
                'uploaded_by' => $document->uploader?->name,
                'created_at' => $document->created_at->toIso8601String(),
                'archived' => $document->deleted_at !== null,
            ]);
    }

    public function upload(User $actor, Clinic $clinic, int $employee, EmployeeDocumentType $type, UploadedFile $file): EmployeeDocument
    {
        $this->authorize($actor);
        // The type comes from the file's content, never from its name or the browser.
        $mime = (string) $file->getMimeType();
        if (! isset(self::EXTENSIONS[$mime])) {
            throw ValidationException::withMessages(['file' => __('Choose a PDF, JPG or PNG file.')]);
        }

        $key = 'employee-documents/'.$clinic->id.'/'.$employee.'/'.Str::uuid();
        if ($file->storeAs(dirname($key), basename($key), self::DISK) === false) {
            throw new RuntimeException('The employee document could not be stored.');
        }

        try {
            return DB::transaction(function () use ($actor, $clinic, $employee, $type, $mime, $key): EmployeeDocument {
                $record = $this->lockEmployee($clinic, $employee);
                $document = new EmployeeDocument;
                $document->clinic_id = $record->clinic_id;
                $document->employee_id = $record->id;
                $document->document_type = $type;
                $document->storage_key = $key;
                $document->mime_type = $mime;
                $document->uploaded_by = $actor->id;
                $this->persist($document);
                $this->record($actor, $document, 'uploaded');

                return $document;
            });
        } catch (Throwable $exception) {
            Storage::disk(self::DISK)->delete($key);
            throw $exception;
        }
    }

    public function changeType(User $actor, Clinic $clinic, int $employee, int $id, EmployeeDocumentType $type): void
    {
        $this->authorize($actor);
        DB::transaction(function () use ($actor, $clinic, $employee, $id, $type): void {
            $document = $this->scoped($this->lockEmployee($clinic, $employee))->lockForUpdate()->findOrFail($id);
            if ($document->document_type === $type) {
                return;
            }
            $document->document_type = $type;
            $this->persist($document);
            $this->record($actor, $document, 'type_changed');
        });
    }

    public function archive(User $actor, Clinic $clinic, int $employee, int $id): void
    {
        $this->authorize($actor);
        DB::transaction(function () use ($actor, $clinic, $employee, $id): void {
            $document = $this->scoped($this->lockEmployee($clinic, $employee))->lockForUpdate()->findOrFail($id);
            if (! $document->delete()) {
                throw new RuntimeException('The employee document archive was cancelled.');
            }
            $this->record($actor, $document, 'archived');
        });
    }

    public function restore(User $actor, Clinic $clinic, int $employee, int $id): void
    {
        $this->authorize($actor);
        DB::transaction(function () use ($actor, $clinic, $employee, $id): void {
            $document = $this->scoped($this->lockEmployee($clinic, $employee))->onlyTrashed()->lockForUpdate()->findOrFail($id);
            if (! $document->restore()) {
                throw new RuntimeException('The employee document restore was cancelled.');
            }
            $this->record($actor, $document, 'restored');
        });
    }

    /** Reading is allowed for a closed clinic; an archived file must be restored first. */
    public function download(User $actor, Clinic $clinic, int $employee, int $id): StreamedResponse
    {
        Gate::forUser($actor)->authorize(Permission::VIEW_EMPLOYEE_DOCUMENTS);
        $record = Employee::query()->where('clinic_id', $clinic->id)->findOrFail($employee);
        $document = $this->scoped($record)->findOrFail($id);
        abort_unless(Storage::disk(self::DISK)->exists($document->storage_key), 404);
        $this->record($actor, $document, 'downloaded');

        return Storage::disk(self::DISK)->download(
            $document->storage_key,
            $document->document_type->value.'-'.$document->id.'.'.self::EXTENSIONS[$document->mime_type],
            ['Content-Type' => $document->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store'],
        );
    }

    private function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_EMPLOYEE_DOCUMENTS);
    }

    private function lockEmployee(Clinic $clinic, int $employee): Employee
    {
        $locked = Clinic::query()->whereKey($clinic->id)->lockForUpdate()->firstOrFail();
        if ($locked->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        return Employee::query()->where('clinic_id', $clinic->id)->whereKey($employee)->lockForUpdate()->firstOrFail();
    }

    /** @return Builder<EmployeeDocument> */
    private function scoped(Employee $employee): Builder
    {
        return EmployeeDocument::query()->where('clinic_id', $employee->clinic_id)->where('employee_id', $employee->id);
    }

    private function persist(EmployeeDocument $document): void
    {
        if (! $document->save()) {
            throw new RuntimeException('The employee document write was cancelled.');
        }
    }

    private function record(User $actor, EmployeeDocument $document, string $event): void
    {
        $this->audit->record('employee.document_'.$event, 'employee_document', $document->id, $actor, clinicId: $document->clinic_id);
    }
}
