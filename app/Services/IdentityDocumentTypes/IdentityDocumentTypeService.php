<?php

namespace App\Services\IdentityDocumentTypes;

use App\Concerns\IdentityDocumentTypeValidationRules;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Services\Audit\MasterDataAudit;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * P01.08 lifecycle: create → edit name/pattern → deactivate/reactivate. No deletion.
 * Pattern edits apply only to documents entered or edited afterwards.
 */
class IdentityDocumentTypeService
{
    use IdentityDocumentTypeValidationRules;

    /** @param array<string, mixed> $input */
    public function create(array $input): IdentityDocumentType
    {
        return $this->write(function () use ($input): IdentityDocumentType {
            $input = $this->normalizeDocumentTypeInput($input);
            $attributes = Validator::make($input, $this->documentTypeRules(true, $input['country_code'] ?? null), $this->documentTypeMessages())->validate();

            $type = new IdentityDocumentType;
            $type->country_code = $attributes['country_code'];
            $type->code = $attributes['code'];

            $this->save($type->fill([
                'name' => $attributes['name'],
                'optional_format_regex' => $attributes['optional_format_regex'] ?? null,
                'is_active' => $attributes['is_active'] ?? true,
            ]));
            if (array_key_exists('translations', $input)) {
                app(IdentityDocumentTypeTranslationService::class)->sync($type, $input['translations']);
            }

            return $type;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): IdentityDocumentType
    {
        return $this->write(function () use ($id, $input): IdentityDocumentType {
            $type = IdentityDocumentType::query()->lockForUpdate()->findOrFail($id);
            $input = $this->normalizeDocumentTypeInput($input);
            $attributes = Validator::make($input, $this->documentTypeRules(false, $type->country_code), $this->documentTypeMessages())->validate();

            $this->save($type->fill($attributes));
            if (array_key_exists('translations', $input)) {
                app(IdentityDocumentTypeTranslationService::class)->sync($type, $input['translations']);
            }

            return $type;
        });
    }

    public function activate(int $id): IdentityDocumentType
    {
        return $this->setActive($id, true);
    }

    public function deactivate(int $id): IdentityDocumentType
    {
        return $this->setActive($id, false);
    }

    private function setActive(int $id, bool $active): IdentityDocumentType
    {
        return $this->write(function () use ($id, $active): IdentityDocumentType {
            $type = IdentityDocumentType::query()->lockForUpdate()->findOrFail($id);

            if ($type->is_active === $active) {
                return $type;
            }

            if ($active && ! DB::table('countries')->where('iso2', $type->country_code)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['is_active' => __('The country of this document type is inactive.')]);
            }

            $type->is_active = $active;

            return $this->save($type);
        });
    }

    /**
     * How many patient documents use each type; null when the patient documents table cannot be read, which the screen
     * shows as "unknown" and never as zero.
     *
     * @param  list<int>  $ids
     * @return array<int, int|null>
     */
    public function documentCounts(array $ids): array
    {
        $counts = array_fill_keys($ids, null);
        if ($ids === []) {
            return $counts;
        }

        try {
            $found = DB::table('patient_identity_documents')->whereIn('document_type_id', $ids)
                ->selectRaw('document_type_id, count(*) as total')->groupBy('document_type_id')->pluck('total', 'document_type_id');
        } catch (QueryException) {
            return $counts;
        }

        foreach ($ids as $id) {
            $counts[$id] = (int) ($found[$id] ?? 0);
        }

        return $counts;
    }

    /** @param Closure(): IdentityDocumentType $operation */
    private function write(Closure $operation): IdentityDocumentType
    {
        try {
            return DB::transaction($operation);
        } catch (UniqueConstraintViolationException $exception) {
            $message = $exception->getPrevious()?->getMessage() ?? '';

            if (str_contains($message, 'identity_document_types.code') || str_contains($message, 'identity_document_types_country_code_unique')) {
                throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
            }

            throw $exception;
        }
    }

    private function save(IdentityDocumentType $type): IdentityDocumentType
    {
        // Field names only, plus the before and after of the active flag; names and patterns are never copied into the audit.
        $changes = [];
        if ($type->exists) {
            foreach (array_keys($type->getDirty()) as $field) {
                $changes[$field] = $field === 'is_active'
                    ? [(string) (int) $type->getOriginal('is_active'), (string) (int) $type->is_active]
                    : [null, 'changed'];
            }
        }

        app(MasterDataAudit::class)->save($type, 'identity_document_type', changes: $changes === [] ? null : $changes);

        return $type;
    }
}
