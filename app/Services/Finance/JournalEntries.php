<?php

namespace App\Services\Finance;

use App\Enums\JournalEntryStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\JournalEntry;
use App\Models\Users\User;
use App\Policies\JournalEntryPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Writes for journal headers. Every state change is a named action; nothing is deleted.
 * Posting and reversal wait for the journal lines of table 143.
 */
final class JournalEntries
{
    private const FIELDS = ['legal_entity_id', 'branch_id', 'accounting_date', 'currency_code', 'description'];

    public function __construct(private readonly JournalEntryPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): JournalEntry
    {
        abort_unless($this->policy->allows($actor, $clinic, 'create'), 403);
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $this->assertOwnBranch($clinic, $branch);
        $this->policy->authorize($actor, $clinic, $branch, 'create');

        return $this->audited($actor, $clinic, 'create', null, function () use ($actor, $clinic, $data): JournalEntry {
            $values = $this->validated($clinic, $data, null);
            $entry = new JournalEntry;
            $entry->forceFill($values + [
                'clinic_id' => $clinic->id, 'journal_no' => $this->nextNumber($clinic), 'source_module' => 'manual',
                'source_event_key' => (string) Str::uuid(), 'status' => JournalEntryStatus::Draft,
                'created_by' => $actor->id, 'created_at' => now()->utc(),
            ]);
            $this->persist($entry);
            $changes = ['journal_no' => [null, $entry->journal_no], 'status' => [null, 'draft']];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [null, $this->text($values[$field])];
            }
            $this->record($actor, $entry, 'created', $changes);

            return $entry;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $this->target($actor, $clinic, $id, 'update');
        $this->assertOwnBranch($clinic, $branch);
        // Moving an entry needs the permission where it is and where it goes.
        $this->policy->authorize($actor, $clinic, $branch, 'update');

        $this->audited($actor, $clinic, 'update', $id, function () use ($actor, $clinic, $id, $data): null {
            $entry = $this->target($actor, $clinic, $id, 'update');
            if ($entry->status !== JournalEntryStatus::Draft) {
                $this->fail('entry', 'Only a draft entry can be edited.');
            }
            $values = $this->validated($clinic, $data, $entry);
            $changes = [];
            foreach (self::FIELDS as $field) {
                $old = $this->text($entry->getAttribute($field));
                if ($old !== $this->text($values[$field])) {
                    $changes[$field] = [$old, $this->text($values[$field])];
                }
            }
            if ($changes !== []) {
                $entry->forceFill($values);
                $this->persist($entry);
                $this->record($actor, $entry, 'updated', $changes);
            }

            return null;
        });
    }

    public function voidDraft(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->target($actor, $clinic, $id, 'reverse');
        $this->audited($actor, $clinic, 'void', $id, function () use ($actor, $clinic, $id, $reason): null {
            $entry = $this->target($actor, $clinic, $id, 'reverse');
            if ($entry->status !== JournalEntryStatus::Draft) {
                $this->fail('entry', 'Only a draft entry can be voided.');
            }
            $entry->status = JournalEntryStatus::Reversed;
            $this->persist($entry);
            $this->record($actor, $entry, 'voided', ['status' => ['draft', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    /** Refused for every entry until table 143 can show that its lines balance. */
    public function post(User $actor, Clinic $clinic, int $id): void
    {
        $this->target($actor, $clinic, $id, 'post');
        $this->audited($actor, $clinic, 'post', $id, function () use ($actor, $clinic, $id): never {
            if ($this->target($actor, $clinic, $id, 'post')->status !== JournalEntryStatus::Draft) {
                $this->fail('entry', 'Only a draft entry can be posted.');
            }
            $this->fail('entry', 'Journal lines are not available yet, so an entry cannot be posted.');
        });
    }

    /** A posted entry is corrected by a reversing entry, which needs lines to mirror. */
    public function reverse(User $actor, Clinic $clinic, int $id): void
    {
        $this->target($actor, $clinic, $id, 'reverse');
        $this->audited($actor, $clinic, 'reverse', $id, function () use ($actor, $clinic, $id): never {
            if ($this->target($actor, $clinic, $id, 'reverse')->status !== JournalEntryStatus::Posted) {
                $this->fail('entry', 'Only a posted entry can be reversed.');
            }
            $this->fail('entry', 'Journal lines are not available yet, so an entry cannot be reversed.');
        });
    }

    /** The clinic's row, locked, for an actor who may do this where it is. */
    private function target(User $actor, Clinic $clinic, int $id, string $action): JournalEntry
    {
        $entry = JournalEntry::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        $this->policy->authorize($actor, $clinic, $entry->branch_id, $action);

        return $entry;
    }

    /**
     * Runs one change in a locked transaction. A refusal is audited after the rollback so that
     * the record is kept.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function audited(User $actor, Clinic $clinic, string $event, ?int $id, callable $change): mixed
    {
        try {
            return DB::transaction(function () use ($clinic, $change): mixed {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();

                return $change();
            });
        } catch (ValidationException $exception) {
            $this->audit->record('clinic.journal_entry_'.$event.'_refused', 'journal_entry', $id, $actor, 'failure', clinicId: $clinic->id);
            throw $exception;
        }
    }

    /** Numbers never repeat: rows are never deleted and the clinic is locked while one is taken. */
    private function nextNumber(Clinic $clinic): string
    {
        $last = JournalEntry::query()->where('clinic_id', $clinic->id)->where('journal_no', 'like', 'JE-%')
            ->orderByRaw('length(journal_no) desc')->orderByDesc('journal_no')->value('journal_no');
        $number = $last === null ? 1 : (int) substr((string) $last, 3) + 1;

        return 'JE-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{legal_entity_id: int, branch_id: int|null, accounting_date: string, currency_code: string, description: string|null}
     */
    private function validated(Clinic $clinic, array $data, ?JournalEntry $current): array
    {
        $entity = (int) $data['legal_entity_id'];
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $currency = (string) $data['currency_code'];
        $description = trim((string) ($data['description'] ?? ''));

        // A legal entity or currency that was retired later may stay on the draft.
        if ($current?->legal_entity_id !== $entity && ! DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)
            ->where('id', $entity)->where('registration_status', 'registered')->exists()) {
            $this->fail('legal_entity_id', 'Select a registered legal entity of this clinic.');
        }
        if ($branch !== null && ! DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $branch)->where('legal_entity_id', $entity)->exists()) {
            $this->fail('branch_id', 'Choose a branch of the selected legal entity.');
        }
        if ($current?->currency_code !== $currency && ! DB::table('currencies')->where('code', $currency)->where('is_active', true)->exists()) {
            $this->fail('currency_code', 'Choose an active currency.');
        }

        return [
            'legal_entity_id' => $entity, 'branch_id' => $branch, 'accounting_date' => (string) $data['accounting_date'],
            'currency_code' => $currency, 'description' => $description === '' ? null : $description,
        ];
    }

    private function assertOwnBranch(Clinic $clinic, ?int $branch): void
    {
        if ($branch !== null && ! DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $branch)->exists()) {
            throw ValidationException::withMessages(['branch_id' => __('Choose a branch of the selected legal entity.')]);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private function persist(JournalEntry $entry): void
    {
        if (! $entry->save()) {
            throw new RuntimeException('The journal entry write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, JournalEntry $entry, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.journal_entry_'.$event, 'journal_entry', $entry->id, $actor, clinicId: $entry->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
