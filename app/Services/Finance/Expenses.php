<?php

namespace App\Services\Finance;

use App\Enums\ExpenseStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Users\User;
use App\Policies\ExpensePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class Expenses
{
    private const FIELDS = ['branch_id', 'category_id', 'supplier_id', 'account_id', 'title', 'expense_no', 'expense_date',
        'currency_code', 'amount', 'description', 'status', 'created_by', 'approved_by', 'deleted_at'];

    public function __construct(private readonly ExpensePolicy $policy, private readonly AuditTrail $audit, private readonly ExpenseBranchAllocations $allocations) {}

    /** @param array<string,mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): Expense
    {
        return $this->change($actor, $clinic, null, 'create', $data);
    }

    /** @param array<string,mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->change($actor, $clinic, $id, 'edit', $data);
    }

    public function approve(User $actor, Clinic $clinic, int $id): void
    {
        $this->change($actor, $clinic, $id, 'approve');
    }

    public function reject(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->change($actor, $clinic, $id, 'reject', ['reason' => $reason]);
    }

    public function void(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->change($actor, $clinic, $id, 'void', ['reason' => $reason]);
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->change($actor, $clinic, $id, 'archive');
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->change($actor, $clinic, $id, 'restore');
    }

    /**
     * @param  'create'|'edit'|'approve'|'reject'|'void'|'archive'|'restore'  $action
     * @param  array<string,mixed>  $data
     */
    private function change(User $actor, Clinic $clinic, ?int $id, string $action, array $data = []): Expense
    {
        try {
            return DB::transaction(function () use ($actor, $clinic, $id, $action, $data): Expense {
                $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
                $access = $this->policy->access($actor, $clinic);
                $allowed = $access[$this->policy->permission($action)];
                abort_if($allowed === [], 403);
                $expense = new Expense;
                if ($id !== null) {
                    $expense = Expense::withTrashed()->where('clinic_id', $clinic->id)->whereIn('branch_id', $allowed)
                        ->lockForUpdate()->findOrFail($id);
                    if (! in_array($action, $this->policy->actions($expense, $access), true)) {
                        $this->fail('expense', 'This action is unavailable for this expense.');
                    }
                }
                $before = $id === null ? [] : $this->snapshot($expense);
                $context = [];
                if (in_array($action, ['create', 'edit'], true)) {
                    $this->policy->authorizeDestination((int) $data['branch_id'], $allowed);
                    if ($id === null) {
                        $expense->forceFill(['clinic_id' => $clinic->id, 'created_by' => $actor->id,
                            'created_at' => now()->utc(), 'expense_no' => trim($data['expense_no'])]);
                    } elseif (trim($data['expense_no']) !== $expense->expense_no) {
                        $this->fail('expense_no', 'The expense number cannot be changed.');
                    }
                    if ($id !== null && (int) $data['branch_id'] !== $expense->branch_id && $this->splitExists()
                        && ! $this->allocations->movable($expense, (int) $data['branch_id'])) {
                        $this->fail('branch_id', 'Clear the branch split before moving the expense to another legal entity.');
                    }
                    $expense->forceFill([
                        'branch_id' => (int) $data['branch_id'], 'category_id' => (int) $data['category_id'],
                        'supplier_id' => $data['supplier_id'] ?? null, 'account_id' => $data['account_id'] ?? null,
                        'title' => trim($data['title']), 'expense_date' => $data['expense_date'],
                        'currency_code' => $data['currency_code'], 'description' => $data['description'] ?? null,
                    ]);
                }
                if (in_array($action, ['create', 'edit', 'approve', 'restore'], true)) {
                    $input = (string) ($data['amount'] ?? $expense->amount);
                    $rounded = $this->validateReferencesAndAmount($expense, $input);
                    if (in_array($action, ['approve', 'restore'], true) && $expense->amount !== $rounded) {
                        $this->fail('amount', 'The currency precision has changed. Review the amount.');
                    }
                    $expense->amount = $rounded;
                    $context['amount_input'] = [null, $input];
                    $context['amount_rounded'] = [null, $rounded];
                }
                if (in_array($action, ['archive', 'restore', 'void'], true)) {
                    $this->checkDependencies($expense, $action);
                }
                if (in_array($action, ['reject', 'void'], true)) {
                    $reason = trim($data['reason']);
                    if ($reason === '' || mb_strlen($reason) > 500) {
                        $this->fail('reason', 'Enter a reason of up to 500 characters.');
                    }
                    $context['reason'] = [null, $reason];
                }
                if ($action === 'approve') {
                    if ($this->splitExists() && ! $this->allocations->approvable($expense)) {
                        $this->fail('expense', 'The branch split must total 100 across eligible branches before approval.');
                    }
                    $expense->status = ExpenseStatus::Approved;
                    $expense->approved_by = $actor->id;
                } elseif ($action === 'reject') {
                    $expense->status = ExpenseStatus::Rejected;
                } elseif ($action === 'void') {
                    $expense->status = ExpenseStatus::Void;
                }
                if ($action === 'edit' && $before === $this->snapshot($expense)) {
                    return $expense;
                }
                $saved = match ($action) {
                    'archive' => $expense->delete(),
                    'restore' => $expense->restore(),
                    default => $expense->save(),
                };
                if (! $saved) {
                    throw new RuntimeException('Expense write cancelled.');
                }
                // Refuse silent precision loss on SQLite's numeric storage.
                $expected = $expense->amount;
                $expense = Expense::withTrashed()->where('clinic_id', $clinic->id)->whereIn('branch_id', $allowed)
                    ->findOrFail($expense->id);
                if ($expense->amount !== $expected) {
                    $this->fail('amount', 'This amount cannot be stored exactly.');
                }
                $event = match ($action) {
                    'create' => 'created', 'edit' => 'updated', 'approve' => 'approved', 'reject' => 'rejected',
                    'void' => 'voided', 'archive' => 'archived', 'restore' => 'restored',
                };
                $log = $this->audit->record('clinic.expense_'.$event, 'expense', $expense->id, $actor, clinicId: $clinic->id);
                foreach ($this->snapshot($expense) as $key => $value) {
                    $context[$key] = [$before[$key] ?? null, $value];
                }
                $context['budget_check'] = [null, 'unavailable'];
                foreach (['branch_id', 'category_id', 'account_id', 'amount', 'currency_code'] as $key) {
                    $context['budget_'.$key] = [null, $expense->getAttribute($key) === null ? null : (string) $expense->getAttribute($key)];
                }
                $this->audit->recordChanges($log, $context);

                return $expense;
            });
        } catch (ValidationException|UniqueConstraintViolationException $error) {
            $this->audit->record('clinic.expense_'.$action.'_refused', 'expense', $id, $actor, 'failure', clinicId: $clinic->id);
            if ($error instanceof UniqueConstraintViolationException) {
                $this->fail('expense_no', 'This expense number is already in use.');
            }
            throw $error;
        }
    }

    private function validateReferencesAndAmount(Expense $expense, string $input): string
    {
        $clinic = $expense->clinic_id;
        if (! DB::table('expense_categories')->where(['clinic_id' => $clinic, 'id' => $expense->category_id, 'is_active' => true])->sharedLock()->first()) {
            $this->fail('category_id', 'Choose an active expense category of this clinic.');
        }
        if ($expense->supplier_id !== null && ! DB::table('suppliers')->where(['clinic_id' => $clinic, 'id' => $expense->supplier_id,
            'status' => 'active'])->whereNull('deleted_at')->sharedLock()->first()) {
            $this->fail('supplier_id', 'Choose an active supplier of this clinic.');
        }
        if ($expense->account_id !== null && ! DB::table('chart_of_accounts')->where(['clinic_id' => $clinic, 'id' => $expense->account_id,
            'is_active' => true, 'account_class' => 'expense'])->whereNull('deleted_at')->sharedLock()->first()) {
            $this->fail('account_id', 'Choose an active expense account of this clinic.');
        }
        $scale = DB::table('currencies')->where(['code' => $expense->currency_code, 'is_active' => true])->sharedLock()->value('minor_units');
        $scale = $scale === null ? -1 : (int) $scale;
        if ($scale < 0 || $scale > 4) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
        $amount = BigDecimal::of($input)->toScale($scale, RoundingMode::HalfUp);
        if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('amount', 'Enter an amount greater than zero.');
        }

        return (string) $amount->toScale(4);
    }

    /** The split table may not be migrated yet. */
    private function splitExists(): bool
    {
        return Schema::hasTable('expense_branch_allocations');
    }

    private function checkDependencies(Expense $expense, string $action): void
    {
        if ($action !== 'void' && (in_array($expense->id, config('expenses.held_ids', []), true)
            || in_array($expense->expense_no, config("expenses.protected_codes.{$expense->clinic_id}", []), true))) {
            $this->fail('expense', 'This expense is protected or in use.');
        }
        $tables = $action === 'void' ? ['expense_payments'] : ['expense_documents', 'expense_payments'];
        foreach ($tables as $table) {
            // Reversed and cancelled payments are history only: they do not stop a void.
            if (Schema::hasTable($table) && DB::table($table)->where('clinic_id', $expense->clinic_id)->where('expense_id', $expense->id)
                ->when($action === 'void', fn ($query) => $query->where('status', '<>', 'reversed'))->exists()) {
                $this->fail('expense', 'This expense is protected or in use.');
            }
        }
    }

    /** @return array<string,string|null> */
    private function snapshot(Expense $expense): array
    {
        $values = [];
        foreach (self::FIELDS as $key) {
            $value = $expense->getAttribute($key);
            $values[$key] = $value instanceof ExpenseStatus ? $value->value : ($value === null ? null : (string) $value);
        }

        return $values;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
