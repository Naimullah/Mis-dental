<?php

namespace App\Services\Finance;

use App\Enums\ExpenseDocumentType;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseDocument;
use App\Models\Users\User;
use App\Policies\ExpenseDocumentPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class ExpenseDocuments
{
    public const MAX_KILOBYTES = 2048;

    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private readonly ExpenseDocumentPolicy $policy, private readonly AuditTrail $audit) {}

    /** @return Builder<ExpenseDocument> */
    public function scoped(Expense $expense): Builder
    {
        return ExpenseDocument::query()->where('expense_documents.clinic_id', $expense->clinic_id)
            ->where('expense_documents.expense_id', $expense->id);
    }

    private function lockParent(User $actor, Clinic $clinic, int $expense, string $action): Expense
    {
        $branches = $this->policy->access($actor, $clinic)[$action];

        return $this->policy->parentExpense($clinic, $expense, $branches, true);
    }

    public function upload(User $actor, Clinic $clinic, int $expense, ExpenseDocumentType $type, UploadedFile $file): void
    {
        $written = null;
        try {
            DB::transaction(function () use ($actor, $clinic, $expense, $type, $file, &$written): void {
                $parent = $this->lockParent($actor, $clinic, $expense, 'create');
                $extension = strtolower($file->getClientOriginalExtension());
                $bytes = $file->isValid() && $file->getSize() <= self::MAX_KILOBYTES * 1024 ? $file->getContent() : '';
                $mime = $this->detectType($bytes);
                if ($mime === null || ($extension === 'jpeg' ? 'jpg' : $extension) !== self::EXTENSIONS[$mime]) {
                    throw ValidationException::withMessages(['file' => __('Choose a PDF, JPG or PNG up to 2 MB.')]);
                }

                $document = new ExpenseDocument;
                $document->clinic_id = $parent->clinic_id;
                $document->expense_id = $parent->id;
                $document->uploaded_by = $actor->id;
                $document->document_type = $type;
                if (! $document->save()) {
                    throw new RuntimeException('Document creation cancelled.');
                }
                // Read the database-generated token only after the parent and document are locked.
                $document = $this->scoped($parent)->findOrFail($document->id);
                $written = $this->path($document);
                try {
                    $stored = Storage::disk('local')->put($written, $bytes, 'private');
                } catch (Throwable) {
                    $stored = false;
                }
                if (! $stored) {
                    throw ValidationException::withMessages(['file' => __('The document could not be saved.')]);
                }
                $this->record($actor, $document, 'uploaded');
            });
        } catch (Throwable $failure) {
            if ($written !== null) {
                try {
                    $removed = Storage::disk('local')->delete($written);
                } catch (Throwable) {
                    $removed = false;
                }
                if (! $removed) {
                    throw new RuntimeException('Expense upload cleanup failed.');
                }
            }
            throw $failure;
        }
    }

    public function changeType(User $actor, Clinic $clinic, int $expense, int $id, ExpenseDocumentType $type): void
    {
        DB::transaction(function () use ($actor, $clinic, $expense, $id, $type): void {
            $parent = $this->lockParent($actor, $clinic, $expense, 'update');
            $document = $this->scoped($parent)->lockForUpdate()->findOrFail($id);
            $previous = $document->document_type;
            if ($previous === $type) {
                return;
            }
            $document->document_type = $type;
            if (! $document->save()) {
                throw new RuntimeException('Document update cancelled.');
            }
            $this->record($actor, $document, 'type_changed', $previous);
        });
    }

    public function archive(User $actor, Clinic $clinic, int $expense, int $id): void
    {
        $this->setArchived($actor, $clinic, $expense, $id, true);
    }

    public function restore(User $actor, Clinic $clinic, int $expense, int $id): void
    {
        $this->setArchived($actor, $clinic, $expense, $id, false);
    }

    private function setArchived(User $actor, Clinic $clinic, int $expense, int $id, bool $archive): void
    {
        DB::transaction(function () use ($actor, $clinic, $expense, $id, $archive): void {
            $parent = $this->lockParent($actor, $clinic, $expense, 'update');
            $document = $this->scoped($parent)->withTrashed()->lockForUpdate()->findOrFail($id);
            if ($document->trashed() === $archive) {
                throw ValidationException::withMessages(['document' => __('The document status has changed. Refresh the list.')]);
            }
            // No child tables reference documents. A retained row continues to reserve its key.
            if (in_array($document->id, config('expense_documents.held_ids', []), true)
                || in_array($parent->id, config('expenses.held_ids', []), true)
                || in_array($parent->expense_no, config("expenses.protected_codes.{$parent->clinic_id}", []), true)) {
                throw ValidationException::withMessages(['document' => __('This document is protected.')]);
            }
            if (! $archive && $this->contents($document) === null) {
                throw ValidationException::withMessages(['document' => __('The retained file is unavailable.')]);
            }
            if (! ($archive ? $document->delete() : $document->restore())) {
                throw new RuntimeException('Document status change cancelled.');
            }
            $this->record($actor, $document, $archive ? 'archived' : 'restored');
        });
    }

    public function download(User $actor, Clinic $clinic, int $expense, int $id): Response
    {
        return DB::transaction(function () use ($actor, $clinic, $expense, $id): Response {
            $parent = $this->lockParent($actor, $clinic, $expense, 'view');
            $document = $this->scoped($parent)->findOrFail($id);
            $file = $this->contents($document);
            abort_if($file === null, 404);
            [$bytes, $mime] = $file;
            $name = $document->document_type->value.'-'.$document->id.'.'.self::EXTENSIONS[$mime];
            $this->record($actor, $document, 'downloaded');

            return response($bytes, 200, [
                'Content-Type' => $mime,
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    private function path(ExpenseDocument $document): string
    {
        return "expense-documents/{$document->clinic_id}/{$document->expense_id}/{$document->storage_key}";
    }

    /** @return array{string,string}|null */
    private function contents(ExpenseDocument $document): ?array
    {
        try {
            $bytes = Storage::disk('local')->get($this->path($document));
        } catch (Throwable) {
            // Filesystem exceptions can contain the private key.
            return null;
        }
        $mime = $this->detectType($bytes);

        return $mime === null || $bytes === null ? null : [$bytes, $mime];
    }

    private function detectType(?string $bytes): ?string
    {
        if ($bytes === null || $bytes === '' || strlen($bytes) > self::MAX_KILOBYTES * 1024) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime === 'application/pdf') {
            return str_starts_with($bytes, '%PDF-') ? $mime : null;
        }

        return isset(self::EXTENSIONS[$mime]) && @getimagesizefromstring($bytes) !== false ? $mime : null;
    }

    private function record(User $actor, ExpenseDocument $document, string $event, ?ExpenseDocumentType $previous = null): void
    {
        $log = $this->audit->record('clinic.expense_document_'.$event, 'expense_document', $document->id, $actor, clinicId: $document->clinic_id);
        $changes = ['expense_id' => [null, (string) $document->expense_id]];
        if ($previous !== null || $event === 'uploaded') {
            $changes['document_type'] = [$previous?->value, $document->document_type->value];
        }
        $this->audit->recordChanges($log, $changes);
    }
}
