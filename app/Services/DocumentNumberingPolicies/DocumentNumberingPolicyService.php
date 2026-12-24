<?php

namespace App\Services\DocumentNumberingPolicies;

use App\Enums\BranchStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * How finance documents are numbered. Every operation needs an active membership of the route's branch granting the
 * view permission and the matching action permission. A branch policy belongs to that branch only; a clinic-wide
 * policy (no branch) is listed at every branch but may only be created or changed by someone holding the permission at
 * the clinic's main branch too (no main branch means no clinic-wide changes). A policy is created inactive; activate
 * and deactivate are the only active-flag changes; clinic, branch scope and document type never change; only an
 * inactive policy can be archived, and restore returns it inactive after the one-policy-per-scope check. Once the later
 * counter table holds a counter for a policy (or has an unexpected shape, which fails closed), its format is locked and
 * it cannot be archived, so issued numbers are never renumbered. No query reaches another clinic's or branch's rows.
 */
final class DocumentNumberingPolicyService
{
    private const EDITABLE = ['prefix', 'include_year', 'number_width', 'reset_period'];

    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<DocumentNumberingPolicy> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $branch = $this->authorize($actor, $branch);

        return DocumentNumberingPolicy::visibleAt((int) $branch->clinic_id, (int) $branch->getKey());
    }

    /** Whether the actor may change clinic-wide policies with this permission (it must also be granted at the route branch). */
    public function clinicWideAllowed(User $actor, ClinicBranch $branch, string $permission): bool
    {
        $main = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->where('is_main_branch', 1)->first();

        return $main !== null && in_array($permission, $this->access->permissions($actor, $main), true);
    }

    /** @param array<string, mixed> $validated Input validated by DocumentNumberingPolicyRequest. */
    public function create(User $actor, ClinicBranch $branch, array $validated): DocumentNumberingPolicy
    {
        return DB::transaction(function () use ($actor, $branch, $validated): DocumentNumberingPolicy {
            $branch = $this->authorize($actor, $branch, Permission::CREATE_DOCUMENT_NUMBERING_POLICIES);
            $wide = ($validated['scope'] ?? null) === 'clinic';
            if ($wide) {
                $this->requireMainBranch($actor, $branch, Permission::CREATE_DOCUMENT_NUMBERING_POLICIES);
            } else {
                $this->assertBranchOpen($branch);
            }

            $policy = new DocumentNumberingPolicy;
            $policy->forceFill([
                'clinic_id' => $branch->clinic_id, 'branch_id' => $wide ? null : $branch->getKey(),
                'document_type' => (string) ($validated['document_type'] ?? ''), 'is_active' => false,
            ]);
            $policy->fill($this->editable($validated));
            if ($this->scopeTaken($policy)) {
                throw ValidationException::withMessages(['document_type' => __('A policy for this document type already exists in this scope.')]);
            }
            $this->persist($policy);
            $this->record($actor, $policy, 'created', [
                'scope' => [null, $wide ? 'clinic' : 'branch'], 'document_type' => [null, (string) $policy->document_type->value],
                ...$this->values($policy, self::EDITABLE), 'is_active' => [null, '0'],
            ]);

            return $policy;
        }, 3);
    }

    /** @param array<string, mixed> $validated Input validated by DocumentNumberingPolicyRequest. */
    public function update(User $actor, ClinicBranch $branch, int $id, array $validated): DocumentNumberingPolicy
    {
        return DB::transaction(function () use ($actor, $branch, $id, $validated): DocumentNumberingPolicy {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES);
            $policy = $this->find($actor, $branch, $id, Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES);
            $policy->fill($this->editable($validated));
            $changes = [];
            foreach (array_keys($policy->getDirty()) as $field) {
                $changes[$field] = [$this->text($policy->getOriginal($field)), $this->text($policy->getAttribute($field))];
            }
            if ($changes === []) {
                return $policy;
            }
            if ($this->locked($policy)) {
                throw ValidationException::withMessages(['prefix' => __('Numbers have already been issued with this policy, so its format cannot change.')]);
            }
            $this->persist($policy);
            $this->record($actor, $policy, 'updated', $changes);

            return $policy;
        }, 3);
    }

    public function activate(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->change($actor, $branch, $id, true, 'activated');
    }

    public function deactivate(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->change($actor, $branch, $id, false, 'deactivated');
    }

    public function archive(User $actor, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $id): void {
            $branch = $this->authorize($actor, $branch, Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES);
            $policy = $this->find($actor, $branch, $id, Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES);
            if ($policy->is_active) {
                throw ValidationException::withMessages(['policy' => __('Make the policy inactive before archiving it.')]);
            }
            if ($this->locked($policy)) {
                throw ValidationException::withMessages(['policy' => __('Numbers have already been issued with this policy, so it cannot be archived.')]);
            }
            if (! $policy->delete()) {
                throw new RuntimeException('Document numbering policy archive failed.');
            }
            $this->record($actor, $policy, 'archived', []);
        }, 3);
    }

    public function restore(User $actor, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $id): void {
            $branch = $this->authorize($actor, $branch, Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES);
            $policy = DocumentNumberingPolicy::visibleAt((int) $branch->clinic_id, (int) $branch->getKey())->onlyTrashed()->lockForUpdate()->findOrFail($id);
            $this->requireScopeRights($actor, $branch, $policy, Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES);
            if ($this->scopeTaken($policy)) {
                throw ValidationException::withMessages(['policy' => __('Another policy for this document type already exists in this scope.')]);
            }
            try {
                if (! $policy->restore()) {
                    throw new RuntimeException('Document numbering policy restore failed.');
                }
            } catch (QueryException $error) {
                $this->rethrowClash($error, 'policy');
            }
            $this->record($actor, $policy, 'restored', []);
        }, 3);
    }

    private function change(User $actor, ClinicBranch $branch, int $id, bool $active, string $event): void
    {
        DB::transaction(function () use ($actor, $branch, $id, $active, $event): void {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES);
            $policy = $this->find($actor, $branch, $id, Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES);
            if ($policy->is_active === $active) {
                throw ValidationException::withMessages(['is_active' => __('This status change is not allowed.')]);
            }
            $policy->forceFill(['is_active' => $active]);
            $this->persist($policy);
            $this->record($actor, $policy, $event, ['is_active' => [$active ? '0' : '1', $active ? '1' : '0']]);
        }, 3);
    }

    /** Checks the actor against this exact branch and returns the branch as stored. */
    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        abort_if(array_diff([Permission::VIEW_DOCUMENT_NUMBERING_POLICIES, ...$required], $this->access->permissions($actor, $branch)) !== [], 403);

        return $branch;
    }

    private function requireMainBranch(User $actor, ClinicBranch $branch, string $permission): void
    {
        abort_unless($this->clinicWideAllowed($actor, $branch, $permission), 403);
    }

    private function requireScopeRights(User $actor, ClinicBranch $branch, DocumentNumberingPolicy $policy, string $permission): void
    {
        if ($policy->branch_id === null) {
            $this->requireMainBranch($actor, $branch, $permission);
        } else {
            $this->assertBranchOpen($branch);
        }
    }

    private function assertBranchOpen(ClinicBranch $branch): void
    {
        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['policy' => __('A closed branch takes no numbering policy changes.')]);
        }
    }

    private function find(User $actor, ClinicBranch $branch, int $id, string $permission): DocumentNumberingPolicy
    {
        $policy = DocumentNumberingPolicy::visibleAt((int) $branch->clinic_id, (int) $branch->getKey())->lockForUpdate()->findOrFail($id);
        $this->requireScopeRights($actor, $branch, $policy, $permission);

        return $policy;
    }

    /** Another non-archived policy of the same clinic, type and scope. */
    private function scopeTaken(DocumentNumberingPolicy $policy): bool
    {
        return DocumentNumberingPolicy::query()->where('clinic_id', $policy->clinic_id)->where('document_type', $policy->document_type->value)
            ->when($policy->branch_id === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $policy->branch_id))
            ->when($policy->exists, fn ($q) => $q->whereKeyNot($policy->getKey()))
            ->exists();
    }

    /**
     * Whether a counter of the later document_number_sequences table already uses this policy. Before that table exists
     * nothing is issued, so nothing is locked; if it exists with a shape this code does not know, everything is locked.
     */
    private function locked(DocumentNumberingPolicy $policy): bool
    {
        if (! Schema::hasTable('document_number_sequences')) {
            return false;
        }
        if (! Schema::hasColumns('document_number_sequences', ['clinic_id', 'numbering_policy_id'])) {
            return true;
        }

        return DB::table('document_number_sequences')->where('clinic_id', $policy->clinic_id)->where('numbering_policy_id', $policy->getKey())->exists();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function editable(array $validated): array
    {
        $values = array_intersect_key($validated, array_flip(self::EDITABLE));
        if (array_key_exists('include_year', $values)) {
            $values['include_year'] = filter_var($values['include_year'], FILTER_VALIDATE_BOOLEAN);
        }

        return $values;
    }

    private function persist(DocumentNumberingPolicy $policy): void
    {
        try {
            if (! $policy->save()) {
                throw new RuntimeException('Document numbering policy save failed.');
            }
        } catch (QueryException $error) {
            $this->rethrowClash($error, 'document_type');
        }
    }

    private function rethrowClash(QueryException $error, string $field): never
    {
        if (str_contains($error->getMessage(), 'UNIQUE constraint failed')) {
            throw ValidationException::withMessages([$field => __('A policy for this document type already exists in this scope.')]);
        }

        throw $error;
    }

    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \BackedEnum => (string) $value->value,
            default => (string) $value,
        };
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function values(DocumentNumberingPolicy $policy, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = [null, $this->text($policy->getAttribute($field))];
        }

        return $out;
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Document type, prefix and format numbers only. */
    private function record(User $actor, DocumentNumberingPolicy $policy, string $event, array $changes): void
    {
        $eventId = $this->audit->record('document_numbering_policy.'.$event, 'document_numbering_policy', $policy->getKey(), $actor, clinicId: (int) $policy->clinic_id);
        $this->audit->recordChanges($eventId, ['branch_id' => [null, $policy->branch_id === null ? null : (string) $policy->branch_id], ...$changes]);
    }
}
