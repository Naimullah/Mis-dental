<?php

namespace App\Services\Finance;

use App\Enums\JournalEntryStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\JournalEntryLine;
use App\Models\Inventory\SupplierPayment;
use App\Models\Laboratory\LaboratoryPayment;
use App\Models\Users\User;
use App\Policies\JournalEntryPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Writes for journal headers. Every state change is a named action; nothing is deleted.
 * A posted entry is never edited: it is corrected by a posted entry that mirrors its lines.
 */
final class JournalEntries
{
    private const PAYMENT_SOURCES = [
        'laboratory_payments' => 'Reverse laboratory payments from the laboratory invoice.',
        'supplier_payments' => 'Reverse supplier payments from the supplier invoice.',
    ];

    private const FIELDS = ['legal_entity_id', 'branch_id', 'accounting_date', 'currency_code', 'description'];

    public function __construct(
        private readonly JournalEntryPolicy $policy,
        private readonly AuditTrail $audit,
        private readonly JournalLineRules $rules,
    ) {}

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
            $this->assertLinesFit($entry, $values);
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

    /**
     * Table 168. Called with the invoice, payment and paying account locked in one transaction. The paid cost goes to
     * an expense account or an inventory asset account.
     */
    public function postSupplierPayment(User $actor, Clinic $clinic, SupplierPayment $payment, int $creator, int $debit, int $asset): JournalEntry
    {
        abort_unless(DB::transactionLevel() > 0 && $payment->clinic_id === $clinic->id && $payment->journal_entry_id === null, 403);
        $account = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->where('id', $payment->financial_account_id)->lockForUpdate()->firstOrFail();
        $this->policy->authorize($actor, $clinic, $account->branch_id, 'create');
        foreach ([[$debit, ['expense', 'asset']], [$asset, ['asset']]] as [$id, $classes]) {
            if ($debit === $asset || ! DB::table('chart_of_accounts')->where(['clinic_id' => $clinic->id, 'id' => $id])->whereIn('account_class', $classes)->sharedLock()->first()) {
                $this->fail('account_id', 'Choose the expense or inventory account and the paying asset account.');
            }
        }
        $values = $this->validated($clinic, [
            'legal_entity_id' => $account->legal_entity_id, 'branch_id' => $account->branch_id,
            'accounting_date' => $payment->paid_at->utc()->toDateString(), 'currency_code' => $payment->currency_code,
            'description' => 'Supplier payment #'.$payment->id,
        ], null);
        $entry = new JournalEntry;
        $entry->forceFill($values + [
            'clinic_id' => $clinic->id, 'journal_no' => $this->nextNumber($clinic), 'source_module' => 'supplier_payments',
            'source_event_key' => (string) $payment->id, 'created_by' => $creator, 'created_at' => now()->utc(),
        ]);
        $this->persist($entry);
        $this->record($actor, $entry, 'created', ['journal_no' => [null, $entry->journal_no], 'supplier_payment_id' => [null, (string) $payment->id],
            'created_by' => [null, (string) $creator], 'status' => [null, 'draft']]);
        $lines = app(JournalEntryLines::class);
        $lines->create($actor, $clinic, $entry->id, ['account_id' => $debit, 'debit' => $payment->amount]);
        $lines->create($actor, $clinic, $entry->id, ['account_id' => $asset, 'credit' => $payment->amount, 'financial_account_id' => $payment->financial_account_id]);
        $this->post($actor, $clinic, $entry->id);

        return $entry->refresh();
    }

    /** Called with the invoice, payment and paying account locked in one transaction. */
    public function postLaboratoryPayment(User $actor, Clinic $clinic, LaboratoryPayment $payment, int $creator, int $expense, int $asset): JournalEntry
    {
        abort_unless(DB::transactionLevel() > 0 && $payment->clinic_id === $clinic->id && $payment->journal_entry_id === null, 403);
        $account = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->where('id', $payment->financial_account_id)->lockForUpdate()->firstOrFail();
        $this->policy->authorize($actor, $clinic, $account->branch_id, 'create');
        foreach (['expense' => $expense, 'asset' => $asset] as $class => $id) {
            if (! DB::table('chart_of_accounts')->where(['clinic_id' => $clinic->id, 'id' => $id, 'account_class' => $class])->sharedLock()->first()) {
                $this->fail('account_id', 'Choose the laboratory expense and paying asset accounts.');
            }
        }
        $values = $this->validated($clinic, [
            'legal_entity_id' => $account->legal_entity_id, 'branch_id' => $account->branch_id,
            'accounting_date' => $payment->paid_at->utc()->toDateString(), 'currency_code' => $payment->currency_code,
            'description' => 'Laboratory payment #'.$payment->id,
        ], null);
        $entry = new JournalEntry;
        $entry->forceFill($values + [
            'clinic_id' => $clinic->id, 'journal_no' => $this->nextNumber($clinic), 'source_module' => 'laboratory_payments',
            'source_event_key' => (string) $payment->id, 'created_by' => $creator, 'created_at' => now()->utc(),
        ]);
        $this->persist($entry);
        $this->record($actor, $entry, 'created', ['journal_no' => [null, $entry->journal_no], 'laboratory_payment_id' => [null, (string) $payment->id],
            'created_by' => [null, (string) $creator], 'status' => [null, 'draft']]);
        $lines = app(JournalEntryLines::class);
        $lines->create($actor, $clinic, $entry->id, ['account_id' => $expense, 'debit' => $payment->amount]);
        $lines->create($actor, $clinic, $entry->id, ['account_id' => $asset, 'credit' => $payment->amount, 'financial_account_id' => $payment->financial_account_id]);
        $this->post($actor, $clinic, $entry->id);

        return $entry->refresh();
    }

    /** Posts a balanced draft in an open period, by someone other than its creator where possible. */
    public function post(User $actor, Clinic $clinic, int $id): void
    {
        $this->target($actor, $clinic, $id, 'post');
        $this->audited($actor, $clinic, 'post', $id, function () use ($actor, $clinic, $id): null {
            $entry = $this->target($actor, $clinic, $id, 'post');
            if ($entry->status !== JournalEntryStatus::Draft) {
                $this->fail('entry', 'Only a draft entry can be posted.');
            }
            if (! JournalLineRules::available()) {
                $this->fail('entry', 'Journal lines are not available yet, so an entry cannot be posted.');
            }
            if ($entry->created_by === $actor->id && $this->anotherAdministrator($clinic, $actor)) {
                $this->fail('entry', 'Another administrator must post an entry you created.');
            }
            $this->assertBalanced($entry);
            $this->assertOpenPeriod($entry, $entry->accounting_date, 'entry');
            $this->markPosted($actor, $entry);
            $this->record($actor, $entry, 'posted', ['status' => ['draft', 'posted']]);

            return null;
        });
    }

    /**
     * Posts an entry with debit and credit swapped, linked to the original, and marks the original
     * reversed, all at once. The accounts may have been retired since; the history is mirrored as it is.
     */
    public function reverse(User $actor, Clinic $clinic, int $id, string $date, string $reason): void
    {
        $this->reverseSource($actor, $clinic, $id, $date, $reason);
    }

    /** @internal Payment reversal owns the balance change, status transition and audit. */
    public function reverseLaboratoryPayment(User $actor, Clinic $clinic, LaboratoryPayment $payment, string $date, string $reason): void
    {
        abort_unless(DB::transactionLevel() > 0 && $payment->clinic_id === $clinic->id && $payment->journal_entry_id !== null, 403);
        $this->reverseSource($actor, $clinic, $payment->journal_entry_id, $date, $reason, 'laboratory_payments', $payment->id);
    }

    /** @internal Payment reversal owns the balance change, status transition and audit. */
    public function reverseSupplierPayment(User $actor, Clinic $clinic, SupplierPayment $payment, string $date, string $reason): void
    {
        abort_unless(DB::transactionLevel() > 0 && $payment->clinic_id === $clinic->id && $payment->journal_entry_id !== null, 403);
        $this->reverseSource($actor, $clinic, $payment->journal_entry_id, $date, $reason, 'supplier_payments', $payment->id);
    }

    private function reverseSource(User $actor, Clinic $clinic, int $id, string $date, string $reason, ?string $module = null, ?int $paymentId = null): void
    {
        $this->target($actor, $clinic, $id, 'reverse');
        $this->audited($actor, $clinic, 'reverse', $id, function () use ($actor, $clinic, $id, $date, $reason, $module, $paymentId): null {
            $entry = $this->target($actor, $clinic, $id, 'reverse');
            // A payment's journal and its mirror change only through that payment.
            $owner = isset(self::PAYMENT_SOURCES[$entry->source_module]) ? $entry->source_module : ($entry->reversal_of_id === null ? null
                : JournalEntry::where('clinic_id', $clinic->id)->whereKey($entry->reversal_of_id)
                    ->whereIn('source_module', array_keys(self::PAYMENT_SOURCES))->value('source_module'));
            if ($module !== null ? ($entry->source_module !== $module || $entry->source_event_key !== (string) $paymentId) : $owner !== null) {
                $this->fail('entry', self::PAYMENT_SOURCES[$module ?? $owner]);
            }
            if ($entry->status !== JournalEntryStatus::Posted) {
                $this->fail('entry', 'Only a posted entry can be reversed.');
            }
            $this->assertOpenPeriod($entry, $date, 'accounting_date');

            $mirror = new JournalEntry;
            $mirror->forceFill([
                'clinic_id' => $clinic->id, 'legal_entity_id' => $entry->legal_entity_id, 'branch_id' => $entry->branch_id,
                'journal_no' => $this->nextNumber($clinic), 'accounting_date' => $date, 'currency_code' => $entry->currency_code,
                'description' => $reason, 'source_module' => 'reversal', 'source_event_key' => 'journal_entry:'.$entry->id,
                'status' => JournalEntryStatus::Draft, 'created_by' => $actor->id, 'created_at' => now()->utc(),
                'reversal_of_id' => $entry->id,
            ]);
            $this->persist($mirror);
            foreach ($this->lines($entry) as $line) {
                $copy = new JournalEntryLine;
                $copy->forceFill(['clinic_id' => $clinic->id, 'journal_entry_id' => $mirror->id, 'debit' => $line->credit, 'credit' => $line->debit]
                    + $line->only(['account_id', 'financial_account_id', 'branch_id', 'description']));
                if (! $copy->save()) {
                    throw new RuntimeException('The journal line write was cancelled.');
                }
                $log = $this->audit->record('clinic.journal_entry_line_created', 'journal_entry_line', $copy->id, $actor, clinicId: $clinic->id);
                $this->audit->recordChanges($log, [
                    'journal_entry_id' => [null, (string) $mirror->id], 'account_id' => [null, (string) $copy->account_id],
                    'debit' => [null, (string) $copy->debit], 'credit' => [null, (string) $copy->credit],
                ]);
            }
            $this->markPosted($actor, $mirror);
            $this->record($actor, $mirror, 'posted', ['journal_no' => [null, $mirror->journal_no], 'reversal_of_id' => [null, (string) $entry->id], 'status' => [null, 'posted']]);
            $entry->status = JournalEntryStatus::Reversed;
            $this->persist($entry);
            $this->record($actor, $entry, 'reversed', ['status' => ['posted', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    private function markPosted(User $actor, JournalEntry $entry): void
    {
        $entry->forceFill(['status' => JournalEntryStatus::Posted, 'posted_by' => $actor->id, 'posted_at' => now()->utc()]);
        $this->persist($entry);
    }

    /** @return Collection<int, JournalEntryLine> */
    private function lines(JournalEntry $entry): Collection
    {
        return JournalEntryLine::query()->where(['clinic_id' => $entry->clinic_id, 'journal_entry_id' => $entry->id])->orderBy('id')->lockForUpdate()->get();
    }

    private function assertBalanced(JournalEntry $entry): void
    {
        $lines = $this->lines($entry);
        if ($lines->count() < 2) {
            $this->fail('entry', 'An entry needs at least two lines before it is posted.');
        }
        $difference = BigDecimal::zero();
        foreach ($lines as $line) {
            $difference = $difference->plus($line->debit)->minus($line->credit);
            $problem = $this->rules->problem($this->header($entry), $this->lineValues($line));
            if ($problem !== null) {
                $this->fail('entry', $problem[1]);
            }
        }
        if (! $difference->isZero()) {
            $this->fail('entry', 'Total debit must equal total credit.');
        }
    }

    /**
     * A change of legal entity, branch or currency must still suit the lines already entered.
     *
     * @param  array{legal_entity_id: int, branch_id: int|null, accounting_date: string, currency_code: string, description: string|null}  $values
     */
    private function assertLinesFit(JournalEntry $entry, array $values): void
    {
        if (! JournalLineRules::available() || ($values['legal_entity_id'] === $entry->legal_entity_id
            && $values['branch_id'] === $entry->branch_id && $values['currency_code'] === $entry->currency_code)) {
            return;
        }
        $header = ['clinic_id' => (int) $entry->clinic_id] + $values;
        foreach ($this->lines($entry) as $line) {
            if ($this->rules->problem($header, $this->lineValues($line), false) !== null) {
                $this->fail('entry', 'Existing lines do not fit this change. Edit or remove them first.');
            }
        }
    }

    /** @return array{clinic_id: int, legal_entity_id: int, branch_id: int|null, currency_code: string} */
    private function header(JournalEntry $entry): array
    {
        return ['clinic_id' => (int) $entry->clinic_id, 'legal_entity_id' => $entry->legal_entity_id,
            'branch_id' => $entry->branch_id, 'currency_code' => $entry->currency_code];
    }

    /** @return array{account_id: int, financial_account_id: int|null, branch_id: int|null, debit: string, credit: string} */
    private function lineValues(JournalEntryLine $line): array
    {
        return ['account_id' => $line->account_id, 'financial_account_id' => $line->financial_account_id,
            'branch_id' => $line->branch_id, 'debit' => $line->debit, 'credit' => $line->credit];
    }

    private function assertOpenPeriod(JournalEntry $entry, string $date, string $field): void
    {
        $open = DB::table('accounting_periods')->where(['clinic_id' => $entry->clinic_id, 'legal_entity_id' => $entry->legal_entity_id, 'status' => 'open'])
            ->whereNull('deleted_at')->whereDate('starts_on', '<=', $date)
            ->where(fn ($period) => $period->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date))
            ->sharedLock()->exists();
        if (! $open) {
            $this->fail($field, 'No open accounting period of the legal entity covers this date.');
        }
    }

    private function anotherAdministrator(Clinic $clinic, User $actor): bool
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return DB::table('user_branch_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('clinic_branches as b', 'b.id', '=', 'm.branch_id')
            ->join('user_branch_roles as ur', 'ur.membership_id', '=', 'm.id')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('m.clinic_id', $clinic->id)->where('m.user_id', '<>', $actor->id)
            ->where('m.status', 'active')->where('m.starts_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('m.ends_at')->orWhere('m.ends_at', '>', $now))
            ->where('u.scope', 'clinic')->where('u.is_active', true)
            ->whereNotIn('b.status', ['suspended', 'closed'])
            ->where('r.scope', 'clinic')->where('r.code', 'clinic_admin')
            ->exists();
    }

    /** The clinic's row, locked, for an actor who may do this where it is. */
    private function target(User $actor, Clinic $clinic, int $id, string $action): JournalEntry
    {
        $entry = JournalEntry::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        abort_unless($this->policy->allowsEntry($actor, $clinic, $entry, $action), 403);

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
