<?php

namespace App\Services\Finance;

use App\Enums\JournalEntryStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\JournalEntryLine;
use App\Models\Users\User;
use App\Policies\JournalEntryPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Writes for the lines of a draft journal entry. Every write is audited with the values it changed. */
final class JournalEntryLines
{
    private const FIELDS = ['account_id', 'financial_account_id', 'branch_id', 'debit', 'credit', 'description'];

    public function __construct(
        private readonly JournalEntryPolicy $policy,
        private readonly AuditTrail $audit,
        private readonly JournalLineRules $rules,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, int $entryId, array $data): JournalEntryLine
    {
        $this->entry($actor, $clinic, $entryId, 'create_lines');

        return $this->audited($actor, $clinic, 'create', null, function () use ($actor, $clinic, $entryId, $data): JournalEntryLine {
            $entry = $this->draft($actor, $clinic, $entryId, 'create_lines');
            $values = $this->validated($entry, $data);
            if ($entry->branch_id === null && $values['branch_id'] !== null) {
                $this->policy->authorize($actor, $clinic, $values['branch_id'], 'create_lines');
            }
            $line = new JournalEntryLine;
            $line->forceFill($values + ['clinic_id' => $clinic->id, 'journal_entry_id' => $entry->id]);
            $this->persist($line);
            $changes = ['journal_entry_id' => [null, (string) $entry->id]];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [null, $this->text($values[$field])];
            }
            $this->record($actor, $line, 'created', $changes);

            return $line;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $entryId, int $id, array $data): void
    {
        $this->entry($actor, $clinic, $entryId, 'update_lines');

        $this->audited($actor, $clinic, 'update', $id, function () use ($actor, $clinic, $entryId, $id, $data): null {
            $entry = $this->draft($actor, $clinic, $entryId, 'update_lines');
            $line = $this->line($entry, $id);
            $values = $this->validated($entry, $data);
            if ($entry->branch_id === null && $values['branch_id'] !== null) {
                $this->policy->authorize($actor, $clinic, $values['branch_id'], 'update_lines');
            }
            $changes = [];
            foreach (self::FIELDS as $field) {
                $old = $this->text($line->getAttribute($field));
                if ($old !== $this->text($values[$field])) {
                    $changes[$field] = [$old, $this->text($values[$field])];
                }
            }
            if ($changes !== []) {
                $line->forceFill($values);
                $this->persist($line);
                $this->record($actor, $line, 'updated', $changes);
            }

            return null;
        });
    }

    /** Only lines of a draft go; the audit log keeps what they held. */
    public function remove(User $actor, Clinic $clinic, int $entryId, int $id): void
    {
        $this->entry($actor, $clinic, $entryId, 'update_lines');

        $this->audited($actor, $clinic, 'remove', $id, function () use ($actor, $clinic, $entryId, $id): null {
            $line = $this->line($this->draft($actor, $clinic, $entryId, 'update_lines'), $id);
            $changes = ['journal_entry_id' => [(string) $line->journal_entry_id, null]];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [$this->text($line->getAttribute($field)), null];
            }
            if (! $line->delete()) {
                throw new RuntimeException('The journal line removal was cancelled.');
            }
            $this->record($actor, $line, 'removed', $changes);

            return null;
        });
    }

    private function entry(User $actor, Clinic $clinic, int $id, string $action): JournalEntry
    {
        $entry = JournalEntry::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        abort_unless($this->policy->allowsEntry($actor, $clinic, $entry, $action), 403);

        return $entry;
    }

    private function draft(User $actor, Clinic $clinic, int $id, string $action): JournalEntry
    {
        $entry = $this->entry($actor, $clinic, $id, $action);
        if ($entry->status !== JournalEntryStatus::Draft) {
            $this->fail('entry', 'Only the lines of a draft entry can change.');
        }

        return $entry;
    }

    private function line(JournalEntry $entry, int $id): JournalEntryLine
    {
        return JournalEntryLine::query()->where(['clinic_id' => $entry->clinic_id, 'journal_entry_id' => $entry->id])->lockForUpdate()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{account_id: int, financial_account_id: int|null, branch_id: int|null, debit: string, credit: string, description: string|null}
     */
    private function validated(JournalEntry $entry, array $data): array
    {
        $debit = BigDecimal::of((string) ($data['debit'] ?? '0'));
        $credit = BigDecimal::of((string) ($data['credit'] ?? '0'));
        if ($debit->isZero() === $credit->isZero()) {
            $this->fail('debit', 'Enter either a debit or a credit.');
        }
        $description = trim((string) ($data['description'] ?? ''));
        $values = [
            'account_id' => (int) $data['account_id'],
            'financial_account_id' => isset($data['financial_account_id']) ? (int) $data['financial_account_id'] : null,
            // A line of a branch entry takes that branch unless another one is named, which is refused.
            'branch_id' => isset($data['branch_id']) ? (int) $data['branch_id'] : $entry->branch_id,
            'debit' => (string) $debit,
            'credit' => (string) $credit,
            'description' => $description === '' ? null : $description,
        ];
        $problem = $this->rules->problem([
            'clinic_id' => (int) $entry->clinic_id, 'legal_entity_id' => $entry->legal_entity_id,
            'branch_id' => $entry->branch_id, 'currency_code' => $entry->currency_code,
        ], $values);
        if ($problem !== null) {
            $this->fail($problem[0], $problem[1]);
        }
        // Four decimals, as stored, once the currency precision has passed.
        $values['debit'] = (string) $debit->toScale(4);
        $values['credit'] = (string) $credit->toScale(4);

        return $values;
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
            $this->audit->record('clinic.journal_entry_line_'.$event.'_refused', 'journal_entry_line', $id, $actor, 'failure', clinicId: $clinic->id);
            throw $exception;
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

    private function persist(JournalEntryLine $line): void
    {
        if (! $line->save()) {
            throw new RuntimeException('The journal line write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, JournalEntryLine $line, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.journal_entry_line_'.$event, 'journal_entry_line', $line->id, $actor, clinicId: $line->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
