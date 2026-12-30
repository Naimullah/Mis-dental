<?php

namespace App\Services\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Finance\FinancialAccount;
use App\Models\Users\User;
use App\Policies\FinancialAccountPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Financial accounts seen from one branch: the branch's own accounts and the accounts of its legal entity that have no
 * branch. Every operation is checked against this exact branch and limited to its clinic. Accounts are archived and
 * restored, never deleted. The identifier is write-only: only a masked tail leaves this service, and each look is
 * audited. No audit row carries the identifier or the account name.
 */
final class FinancialAccountService
{
    /** Later tables that will reference an account. A table without the expected column fails closed. */
    private const DEPENDENTS = [
        'patient_payments', 'account_balances', 'payroll_payments', 'expense_payments', 'laboratory_payments', 'supplier_payments', 'journal_entry_lines', 'financial_transfers', 'patient_refunds',
    ];

    public function __construct(
        private readonly FinancialAccountPolicy $policy,
        private readonly AuditTrail $audit,
    ) {}

    /** A transfer names two accounts; every other table names one. An unknown shape counts as in use. */
    private function uses(string $table, int $accountId): bool
    {
        $columns = $table === 'financial_transfers' ? ['from_account_id', 'to_account_id'] : ['financial_account_id'];
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column) || DB::table($table)->where($column, $accountId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @return Builder<FinancialAccount> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        return $this->scope($this->authorize($actor, $branch, 'view'));
    }

    /** Whether a new account may be opened here: the branch is linked to a registered legal entity and is not closed. */
    public function openable(ClinicBranch $branch): bool
    {
        return $branch->getRawOriginal('status') !== 'closed' && $branch->legal_entity_id !== null
            && $this->registered((int) $branch->clinic_id, (int) $branch->legal_entity_id);
    }

    /** @param array<string, mixed> $data Input validated by FinancialAccountRequest. */
    public function create(User $actor, ClinicBranch $branch, array $data): FinancialAccount
    {
        return DB::transaction(function () use ($actor, $branch, $data): FinancialAccount {
            $branch = $this->authorize($actor, $branch, 'create');
            if (! $this->openable($branch)) {
                throw ValidationException::withMessages(['scope' => __('This branch has no registered legal entity for new accounts.')]);
            }
            $this->requireActiveCurrency((string) $data['currency_code']);
            $this->requireDefaultIsActive($data);

            $now = $this->now();
            $account = new FinancialAccount([
                'account_name' => $data['account_name'], 'account_identifier_encrypted' => $data['account_identifier'],
                'is_default' => (bool) $data['is_default'], 'allow_negative' => (bool) $data['allow_negative'], 'is_active' => (bool) $data['is_active'],
            ]);
            $account->forceFill([
                'clinic_id' => (int) $branch->clinic_id, 'legal_entity_id' => (int) $branch->legal_entity_id,
                'branch_id' => $data['scope'] === 'branch' ? (int) $branch->getKey() : null,
                'code' => $data['code'], 'account_type' => $data['account_type'], 'currency_code' => $data['currency_code'],
                'created_by' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($account->is_default) {
                $this->clearDefault($actor, $account);
            }
            $this->save($account);
            $this->record($actor, $account, 'created', [
                'legal_entity_id' => [null, (string) $account->legal_entity_id],
                'is_active' => [null, $account->is_active ? '1' : '0'], 'is_default' => [null, $account->is_default ? '1' : '0'],
                'account_name' => [null, 'changed'], 'account_identifier' => [null, 'changed'],
            ]);

            return $account;
        }, 3);
    }

    /** @param array<string, mixed> $data Input validated by FinancialAccountRequest. */
    public function update(User $actor, ClinicBranch $branch, int $accountId, array $data): FinancialAccount
    {
        return DB::transaction(function () use ($actor, $branch, $accountId, $data): FinancialAccount {
            $branch = $this->authorize($actor, $branch, 'update');
            $account = $this->scope($branch)->lockForUpdate()->findOrFail($accountId);
            $this->requireDefaultIsActive($data);

            $changes = [];
            if ($account->account_name !== $data['account_name']) {
                $changes['account_name'] = [null, 'changed'];
                $account->account_name = (string) $data['account_name'];
            }
            foreach (['is_default', 'allow_negative', 'is_active'] as $flag) {
                $new = (bool) $data[$flag];
                if ($account->getAttribute($flag) !== $new) {
                    $changes[$flag] = [$new ? '0' : '1', $new ? '1' : '0'];
                    $account->setAttribute($flag, $new);
                }
            }
            // A typed identifier always replaces the old one; comparing them would tell a guesser whether they match.
            if (($data['account_identifier'] ?? null) !== null) {
                $changes['account_identifier'] = [null, 'changed'];
                $account->account_identifier_encrypted = (string) $data['account_identifier'];
            }
            if ($changes === []) {
                return $account;
            }
            $account->forceFill(['updated_at' => $this->now()]);
            if (($changes['is_default'][1] ?? null) === '1') {
                $this->clearDefault($actor, $account);
            }
            $this->save($account);
            $this->record($actor, $account, 'updated', $changes);

            return $account;
        }, 3);
    }

    public function archive(User $actor, ClinicBranch $branch, int $accountId): void
    {
        DB::transaction(function () use ($actor, $branch, $accountId): void {
            $branch = $this->authorize($actor, $branch, 'archive');
            $account = $this->scope($branch)->lockForUpdate()->findOrFail($accountId);
            if ($account->is_active) {
                throw ValidationException::withMessages(['account' => __('Make the account inactive before archiving it.')]);
            }
            foreach (self::DEPENDENTS as $table) {
                if (Schema::hasTable($table) && $this->uses($table, $accountId)) {
                    throw ValidationException::withMessages(['account' => __('This account may still be in use.')]);
                }
            }
            $now = $this->now();
            $account->forceFill(['deleted_at' => $now, 'updated_at' => $now]);
            $this->save($account);
            $this->record($actor, $account, 'archived', []);
        }, 3);
    }

    /** A restored account stays inactive. Its code was never freed and archiving left it not default. */
    public function restore(User $actor, ClinicBranch $branch, int $accountId): void
    {
        DB::transaction(function () use ($actor, $branch, $accountId): void {
            $branch = $this->authorize($actor, $branch, 'restore');
            $account = $this->scope($branch)->onlyTrashed()->lockForUpdate()->findOrFail($accountId);
            if (! $this->registered($account->clinic_id, $account->legal_entity_id)) {
                throw ValidationException::withMessages(['account' => __('The legal entity of this account is not registered.')]);
            }
            $this->requireActiveCurrency($account->currency_code, 'account');
            $account->forceFill(['deleted_at' => null, 'updated_at' => $this->now()]);
            $this->save($account);
            $this->record($actor, $account, 'restored', []);
        }, 3);
    }

    /** The last four characters behind dots, or only dots for a short identifier. The look is audited. */
    public function reveal(User $actor, ClinicBranch $branch, int $accountId): string
    {
        return DB::transaction(function () use ($actor, $branch, $accountId): string {
            $branch = $this->authorize($actor, $branch, 'reveal');
            $account = $this->scope($branch)->findOrFail($accountId);
            $identifier = $account->account_identifier_encrypted;
            $this->record($actor, $account, 'revealed', []);

            return mb_strlen($identifier) >= 8 ? '•••• '.mb_substr($identifier, -4) : '••••';
        }, 3);
    }

    private function authorize(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        $this->policy->authorize($actor, $branch, $action);

        return $branch;
    }

    /** @return Builder<FinancialAccount> */
    private function scope(ClinicBranch $branch): Builder
    {
        return FinancialAccount::query()->where('financial_accounts.clinic_id', $branch->clinic_id)
            ->where(function (Builder $query) use ($branch): void {
                $query->where('financial_accounts.branch_id', $branch->getKey())
                    ->orWhere(fn (Builder $entity) => $entity->whereNull('financial_accounts.branch_id')
                        ->where('financial_accounts.legal_entity_id', $branch->legal_entity_id ?? 0));
            });
    }

    private function registered(int $clinicId, int $legalEntityId): bool
    {
        return DB::table('clinic_legal_entities')->where('clinic_id', $clinicId)->where('id', $legalEntityId)
            ->where('registration_status', 'registered')->exists();
    }

    private function requireActiveCurrency(string $code, string $field = 'currency_code'): void
    {
        if (! DB::table('currencies')->where('code', $code)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([$field => __('Select an active currency.')]);
        }
    }

    /** @param array<string, mixed> $data */
    private function requireDefaultIsActive(array $data): void
    {
        if ((bool) $data['is_default'] && ! (bool) $data['is_active']) {
            throw ValidationException::withMessages(['is_default' => __('An inactive account cannot be the default.')]);
        }
    }

    /** Takes the default away from the other account of the same scope, before the new default is saved. */
    private function clearDefault(User $actor, FinancialAccount $account): void
    {
        $others = FinancialAccount::query()->where('clinic_id', $account->clinic_id)->where('legal_entity_id', $account->legal_entity_id)
            ->where('currency_code', $account->currency_code)->where('branch_id', $account->branch_id)->where('is_default', true)
            ->when($account->exists, fn (Builder $query) => $query->whereKeyNot($account->getKey()))->lockForUpdate()->get();
        foreach ($others as $other) {
            $other->forceFill(['is_default' => false, 'updated_at' => $this->now()]);
            $this->save($other);
            $this->record($actor, $other, 'updated', ['is_default' => ['1', '0']]);
        }
    }

    private function save(FinancialAccount $account): void
    {
        try {
            if (! $account->save()) {
                throw new RuntimeException('Financial account save failed.');
            }
        } catch (QueryException $error) {
            if (str_contains($error->getMessage(), 'UNIQUE constraint failed: financial_accounts.clinic_id, financial_accounts.code')) {
                throw ValidationException::withMessages(['code' => __('This account code is already used in this clinic.')]);
            }
            // The original message carries the bound values, the encrypted identifier among them.
            throw new RuntimeException('Financial account save failed.');
        }
    }

    private function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Field names, ids and flags only. */
    private function record(User $actor, FinancialAccount $account, string $event, array $changes): void
    {
        $eventId = $this->audit->record('financial_account.'.$event, 'financial_account', $account->getKey(), $actor, clinicId: (int) $account->clinic_id);
        $branchId = $account->branch_id;
        $this->audit->recordChanges($eventId, ['branch_id' => [null, $branchId === null ? 'none' : (string) $branchId], ...$changes]);
    }
}
