<?php

namespace App\Services\Documents;

use App\Enums\BranchStatus;
use App\Models\Clinics\Clinic;
use App\Models\Documents\DocumentTemplate;
use App\Models\Users\User;
use App\Policies\DocumentTemplatePolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Table 118: create, edit, activate and deactivate a clinic's print templates. A change to printed content raises
 * version_no; earlier text is not kept. Audit records name the fields, never the header or footer text.
 */
class DocumentTemplates
{
    public function __construct(private readonly DocumentTemplatePolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): void
    {
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $this->checkBranch($clinic, $branchId);
        $this->policy->authorize($actor, $clinic, 'create', $branchId);

        try {
            DB::transaction(function () use ($actor, $clinic, $data, $branchId): void {
                $this->checkLocale($clinic, (string) $data['locale_code']);
                $template = new DocumentTemplate($data);
                $template->clinic_id = $clinic->id;
                $template->branch_id = $branchId;
                $template->code = (string) $data['code'];
                $template->name = $template->title;
                $template->is_active = true;
                $this->persist($template);
                $this->record($actor, $template, 'created', ['version_no' => [null, '1']]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('This template code is already in use.')]);
        }
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $template = $this->locked($actor, $clinic, $id);
            $keptLocale = $template->locale_code;
            $template->fill($data);
            $changed = array_keys(array_intersect_key($template->getDirty(), array_flip(DocumentTemplate::PRINTED)));
            if ($changed === []) {
                return;
            }
            if ($template->locale_code !== $keptLocale) {
                $this->checkLocale($clinic, $template->locale_code);
            }
            $old = (int) $template->getOriginal('version_no');
            $template->version_no = $old + 1;
            // Branch settings list templates by name.
            $template->name = $template->title;
            $this->persist($template);
            $changes = ['version_no' => [(string) $old, (string) $template->version_no]];
            foreach ($changed as $field) {
                $changes[$field] = [null, 'changed'];
            }
            $this->record($actor, $template, 'updated', $changes);
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $id, bool $active): void
    {
        DB::transaction(function () use ($actor, $clinic, $id, $active): void {
            $template = $this->locked($actor, $clinic, $id);
            if ($template->is_active === $active) {
                return;
            }
            $template->is_active = $active;
            $this->persist($template);
            $this->record($actor, $template, $active ? 'activated' : 'deactivated', ['is_active' => [$active ? '0' : '1', $active ? '1' : '0']]);
        });
    }

    /** The row of this clinic, with the branch and permission checks for changing it. */
    private function locked(User $actor, Clinic $clinic, int $id): DocumentTemplate
    {
        $this->policy->authorize($actor, $clinic, 'update');
        $template = DocumentTemplate::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        $this->checkBranch($clinic, $template->branch_id);
        $this->policy->authorize($actor, $clinic, 'update', $template->branch_id);

        return $template;
    }

    private function checkBranch(Clinic $clinic, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }
        $status = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $branchId)->value('status');
        if ($status === null) {
            throw ValidationException::withMessages(['branch_id' => __('Choose a branch of this clinic.')]);
        }
        if ($status === BranchStatus::Closed->value) {
            throw ValidationException::withMessages(['branch_id' => __('A closed clinic or branch cannot be changed.')]);
        }
    }

    private function checkLocale(Clinic $clinic, string $code): void
    {
        $enabled = DB::table('clinic_supported_locales as c')->join('locales as l', 'l.code', '=', 'c.locale_code')
            ->where('c.clinic_id', $clinic->id)->where('c.locale_code', $code)->where('c.is_enabled', true)->where('l.is_active', true)->exists();
        if (! $enabled) {
            throw ValidationException::withMessages(['locale_code' => __('Choose a language enabled for this clinic.')]);
        }
    }

    private function persist(DocumentTemplate $template): void
    {
        if (! $template->save()) {
            throw new RuntimeException('The document template write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, DocumentTemplate $template, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.document_template_'.$event, 'document_template', $template->id, $actor, clinicId: $template->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
