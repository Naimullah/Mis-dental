<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Finance\RecurringExpense;
use App\Models\Users\User;
use App\Policies\RecurringExpensePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Writes for recurring expense templates. Nothing here creates an expense or a payment. */
final class RecurringExpenses
{
    private const FIELDS = ['branch_id', 'category_id', 'title', 'expected_amount', 'currency_code', 'frequency', 'starts_on', 'next_due_on', 'is_active'];

    public function __construct(private readonly RecurringExpensePolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): RecurringExpense
    {
        abort_unless($this->policy->allows($actor, $clinic, 'create'), 403);
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $this->assertBranch($clinic, $branch);
        $this->policy->authorize($actor, $clinic, $branch, 'create');

        return $this->audited($actor, $clinic, 'create', null, function () use ($actor, $clinic, $data): RecurringExpense {
            $values = $this->validated($clinic, $data, null);
            $expense = new RecurringExpense;
            $expense->forceFill([...$values, 'clinic_id' => $clinic->id]);
            $this->persist($expense);
            $changes = [];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [null, $this->text($values[$field])];
            }
            $this->record($actor, $expense, 'created', $changes);

            return $expense;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $this->target($actor, $clinic, $id);
        $this->assertBranch($clinic, $branch);
        // Moving a template needs the permission where it is and where it goes.
        $this->policy->authorize($actor, $clinic, $branch, 'update');

        $this->audited($actor, $clinic, 'update', $id, function () use ($actor, $clinic, $id, $data): null {
            $expense = $this->target($actor, $clinic, $id);
            if ($expense->trashed()) {
                $this->fail('expense', 'Restore the recurring expense before editing it.');
            }
            $values = $this->validated($clinic, $data, $expense);
            $changes = [];
            foreach (self::FIELDS as $field) {
                $old = $this->text($expense->getAttribute($field));
                if ($old !== $this->text($values[$field])) {
                    $changes[$field] = [$old, $this->text($values[$field])];
                }
            }
            if ($changes !== []) {
                $expense->forceFill($values);
                $this->persist($expense);
                $this->record($actor, $expense, 'updated', $changes);
            }

            return null;
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->target($actor, $clinic, $id);
        $this->audited($actor, $clinic, 'archive', $id, function () use ($actor, $clinic, $id): null {
            $expense = $this->target($actor, $clinic, $id);
            if ($expense->trashed()) {
                $this->fail('expense', 'This recurring expense is already archived.');
            }
            if (! $expense->delete()) {
                throw new RuntimeException('The recurring expense write was cancelled.');
            }
            $this->record($actor, $expense, 'archived', ['deleted_at' => [null, $expense->deleted_at?->toISOString()]]);

            return null;
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->target($actor, $clinic, $id);
        $this->audited($actor, $clinic, 'restore', $id, function () use ($actor, $clinic, $id): null {
            $expense = $this->target($actor, $clinic, $id);
            if (! $expense->trashed()) {
                $this->fail('expense', 'This recurring expense is not archived.');
            }
            // Restoring is a new use of the category, currency and title, so all are checked again.
            $this->assertCategory($clinic, $expense->category_id);
            $this->assertCurrency($expense->currency_code);
            $this->assertTitle($clinic, $expense->branch_id, $expense->title, $expense->id);
            $deletedAt = $expense->getRawOriginal('deleted_at');
            if (! $expense->restore()) {
                throw new RuntimeException('The recurring expense write was cancelled.');
            }
            $this->record($actor, $expense, 'restored', ['deleted_at' => [$deletedAt, null]]);

            return null;
        });
    }

    /** The clinic's row, locked, for an actor who may update it where it is. */
    private function target(User $actor, Clinic $clinic, int $id): RecurringExpense
    {
        $expense = RecurringExpense::query()->withTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        $this->policy->authorize($actor, $clinic, $expense->branch_id, 'update');

        return $expense;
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
        } catch (ValidationException|UniqueConstraintViolationException $exception) {
            $this->audit->record('clinic.recurring_expense_'.$event.'_refused', 'recurring_expense', $id, $actor, 'failure', clinicId: $clinic->id);
            if ($exception instanceof UniqueConstraintViolationException) {
                $this->fail('title', 'This branch already has a recurring expense with that title.');
            }
            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{branch_id: int|null, category_id: int, title: string, expected_amount: string, currency_code: string, frequency: string, starts_on: string, next_due_on: string, is_active: bool}
     */
    private function validated(Clinic $clinic, array $data, ?RecurringExpense $current): array
    {
        $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $category = (int) $data['category_id'];
        $currency = (string) $data['currency_code'];
        $title = trim((string) $data['title']);
        // A category or currency that was deactivated later may stay on the template.
        if ($current?->category_id !== $category) {
            $this->assertCategory($clinic, $category);
        }
        if ($current?->currency_code !== $currency) {
            $this->assertCurrency($currency);
        }
        $this->assertTitle($clinic, $branch, $title, $current?->id);

        $minor = DB::table('currencies')->where('code', $currency)->value('minor_units');
        $scale = $minor === null ? -1 : (int) $minor;
        if ($scale < 0 || $scale > 4) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
        $amount = BigDecimal::of((string) $data['expected_amount'])->toScale($scale, RoundingMode::HalfUp);
        if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('expected_amount', 'Enter an amount greater than zero.');
        }
        if ((string) $data['next_due_on'] < (string) $data['starts_on']) {
            $this->fail('next_due_on', 'The next due date cannot be before the start date.');
        }

        return [
            'branch_id' => $branch, 'category_id' => $category, 'title' => $title,
            'expected_amount' => (string) $amount->toScale(4), 'currency_code' => $currency,
            'frequency' => (string) $data['frequency'], 'starts_on' => (string) $data['starts_on'],
            'next_due_on' => (string) $data['next_due_on'], 'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    private function assertBranch(Clinic $clinic, ?int $branch): void
    {
        if ($branch !== null && ! DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $branch)->exists()) {
            $this->fail('branch_id', 'Choose a branch of this clinic.');
        }
    }

    private function assertCategory(Clinic $clinic, int $category): void
    {
        if (! DB::table('expense_categories')->where('clinic_id', $clinic->id)->where('id', $category)->where('is_active', true)->exists()) {
            $this->fail('category_id', 'Choose an active expense category of this clinic.');
        }
    }

    private function assertCurrency(string $currency): void
    {
        if (! DB::table('currencies')->where('code', $currency)->where('is_active', true)->exists()) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
    }

    private function assertTitle(Clinic $clinic, ?int $branch, string $title, ?int $except): void
    {
        $taken = DB::table('recurring_expenses')->where('clinic_id', $clinic->id)->whereNull('deleted_at')
            ->whereRaw('COALESCE(branch_id, 0) = ?', [$branch ?? 0])->whereRaw('lower(title) = lower(?)', [$title])
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))->exists();
        if ($taken) {
            $this->fail('title', 'This branch already has a recurring expense with that title.');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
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

    private function persist(RecurringExpense $expense): void
    {
        if (! $expense->save()) {
            throw new RuntimeException('The recurring expense write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, RecurringExpense $expense, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.recurring_expense_'.$event, 'recurring_expense', $expense->id, $actor, clinicId: $expense->clinic_id);
        $this->audit->recordChanges($log, array_filter($changes, fn (array $change): bool => $change[0] !== null || $change[1] !== null));
    }
}
