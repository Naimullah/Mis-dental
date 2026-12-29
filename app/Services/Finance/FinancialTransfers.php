<?php

namespace App\Services\Finance;

use App\Enums\FinancialTransferStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\FinancialTransfer;
use App\Models\Users\User;
use App\Policies\FinancialTransferPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

/**
 * Writes for transfers between two accounts of one legal entity. Posting moves both balances
 * together and reversing puts both back. No journal entry is written.
 */
final class FinancialTransfers
{
    private const FIELDS = ['from_account_id', 'to_account_id', 'from_amount', 'to_amount', 'from_currency_code',
        'to_currency_code', 'exchange_rate_snapshot'];

    public function __construct(
        private readonly FinancialTransferPolicy $policy,
        private readonly AccountBalanceService $balances,
        private readonly AuditTrail $audit,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): FinancialTransfer
    {
        abort_unless($this->policy->allows($actor, $clinic, 'create'), 403);

        return $this->guarded($actor, $clinic, 'create', null, function () use ($actor, $clinic, $data): FinancialTransfer {
            $values = $this->validated($actor, $clinic, $data, 'create');
            $key = (string) $data['idempotency_key'];
            $repeat = FinancialTransfer::query()->where('clinic_id', $clinic->id)->where('idempotency_key', $key)->first();
            if ($repeat !== null) {
                // The same form sent twice: answer with what the first one made.
                if ($repeat->from_account_id !== $values['from_account_id'] || $repeat->to_account_id !== $values['to_account_id']
                    || $repeat->from_amount !== $values['from_amount'] || $repeat->to_amount !== $values['to_amount']
                    || substr($repeat->transferred_at, 0, 10) !== $data['transferred_on']) {
                    $this->fail('idempotency_key', 'This form was already used. Start a new transfer.');
                }

                return $repeat;
            }

            $transfer = new FinancialTransfer;
            $transfer->forceFill($values + [
                'clinic_id' => $clinic->id, 'transfer_no' => $this->nextNumber($clinic), 'status' => FinancialTransferStatus::Pending,
                'transferred_at' => $data['transferred_on'].' 00:00:00', 'idempotency_key' => $key,
            ]);
            $this->persist($transfer);
            $this->assertStored($transfer, $values);
            $changes = ['transfer_no' => [null, $transfer->transfer_no], 'transferred_on' => [null, (string) $data['transferred_on']], 'status' => [null, 'pending']];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [null, (string) $values[$field]];
            }
            $this->record($actor, $transfer, 'created', $changes);

            return $transfer;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->target($actor, $clinic, $id, 'update');

        $this->guarded($actor, $clinic, 'update', $id, function () use ($actor, $clinic, $id, $data): null {
            $transfer = $this->pending($this->target($actor, $clinic, $id, 'update'), 'Only a pending transfer can be changed.');
            $values = $this->validated($actor, $clinic, $data, 'update');
            $changes = [];
            foreach (self::FIELDS as $field) {
                $old = (string) $transfer->getAttribute($field);
                if ($old !== (string) $values[$field]) {
                    $changes[$field] = [$old, (string) $values[$field]];
                }
            }
            $old = substr($transfer->transferred_at, 0, 10);
            if ($old !== $data['transferred_on']) {
                $changes['transferred_on'] = [$old, (string) $data['transferred_on']];
            }
            if ($changes !== []) {
                $transfer->forceFill($values + ['transferred_at' => $data['transferred_on'].' 00:00:00']);
                $this->persist($transfer);
                $this->assertStored($transfer, $values);
                $this->record($actor, $transfer, 'updated', $changes);
            }

            return null;
        });
    }

    /** A pending transfer is dropped without moving money. It takes the reverse permission. */
    public function cancel(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->target($actor, $clinic, $id, 'reverse');

        $this->guarded($actor, $clinic, 'cancel', $id, function () use ($actor, $clinic, $id, $reason): null {
            $transfer = $this->pending($this->target($actor, $clinic, $id, 'reverse'), 'Only a pending transfer can be cancelled.');
            $transfer->status = FinancialTransferStatus::Reversed;
            $this->persist($transfer);
            $this->record($actor, $transfer, 'cancelled', ['status' => ['pending', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    public function post(User $actor, Clinic $clinic, int $id): void
    {
        $this->target($actor, $clinic, $id, 'post');

        $this->guarded($actor, $clinic, 'post', $id, function () use ($actor, $clinic, $id): null {
            $transfer = $this->pending($this->target($actor, $clinic, $id, 'post'), 'Only a pending transfer can be posted.');
            [$from, $to] = $this->accounts($clinic, $transfer->from_account_id, $transfer->to_account_id);
            $this->assertUsable($from, $to);
            if ($from->currency_code !== $transfer->from_currency_code || $to->currency_code !== $transfer->to_currency_code) {
                $this->fail('transfer', 'The accounts no longer match this transfer.');
            }
            if (substr($transfer->transferred_at, 0, 10) > now($this->zone($clinic, $from->branch_id ?? $to->branch_id))->toDateString()) {
                $this->fail('transfer', 'A transfer cannot be posted before its date.');
            }

            $transfer->status = FinancialTransferStatus::Posted;
            $this->persist($transfer);
            $this->balances->adjust($clinic->id, (int) $from->id, BigDecimal::of($transfer->from_amount)->negated(),
                (bool) $from->allow_negative, 'The source account balance is too low for this transfer.');
            $this->balances->adjust($clinic->id, (int) $to->id, BigDecimal::of($transfer->to_amount), true);
            $this->record($actor, $transfer, 'posted', ['status' => ['pending', 'posted']]);

            return null;
        });
    }

    public function reverse(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->target($actor, $clinic, $id, 'reverse');

        $this->guarded($actor, $clinic, 'reverse', $id, function () use ($actor, $clinic, $id, $reason): null {
            $transfer = $this->target($actor, $clinic, $id, 'reverse');
            if ($transfer->status !== FinancialTransferStatus::Posted) {
                $this->fail('transfer', 'Only a posted transfer can be reversed.');
            }
            [$from, $to] = $this->accounts($clinic, $transfer->from_account_id, $transfer->to_account_id);
            $transfer->status = FinancialTransferStatus::Reversed;
            $this->persist($transfer);
            $this->balances->adjust($clinic->id, (int) $to->id, BigDecimal::of($transfer->to_amount)->negated(),
                (bool) $to->allow_negative, 'The destination account no longer holds this money.');
            $this->balances->adjust($clinic->id, (int) $from->id, BigDecimal::of($transfer->from_amount), true);
            $this->record($actor, $transfer, 'reversed', ['status' => ['posted', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    /** The clinic's row, locked, for an actor who may do this for both accounts. */
    private function target(User $actor, Clinic $clinic, int $id, string $action): FinancialTransfer
    {
        abort_unless($this->policy->allows($actor, $clinic, $action), 403);
        $transfer = FinancialTransfer::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        [$from, $to] = $this->accounts($clinic, $transfer->from_account_id, $transfer->to_account_id);
        abort_unless($this->policy->covers($this->policy->scope($actor, $clinic, $action), $from->branch_id, $to->branch_id), 403);

        return $transfer;
    }

    private function pending(FinancialTransfer $transfer, string $refusal): FinancialTransfer
    {
        if ($transfer->status !== FinancialTransferStatus::Pending) {
            $this->fail('transfer', $refusal);
        }

        return $transfer;
    }

    /** @return array{0: stdClass, 1: stdClass} the two accounts of this clinic, locked in id order */
    private function accounts(Clinic $clinic, int $fromId, int $toId): array
    {
        $rows = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->whereIn('id', [$fromId, $toId])->orderBy('id')->lockForUpdate()
            ->get(['id', 'legal_entity_id', 'branch_id', 'currency_code', 'is_active', 'allow_negative', 'deleted_at']);
        foreach ($rows as $row) {
            $row->branch_id = $row->branch_id === null ? null : (int) $row->branch_id;
        }
        $from = $rows->firstWhere('id', $fromId);
        $to = $rows->firstWhere('id', $toId);
        if ($from === null) {
            $this->fail('from_account_id', 'Choose an active account of this clinic.');
        }
        if ($to === null) {
            $this->fail('to_account_id', 'Choose an active account of this clinic.');
        }

        return [$from, $to];
    }

    private function assertUsable(stdClass $from, stdClass $to): void
    {
        foreach (['from_account_id' => $from, 'to_account_id' => $to] as $field => $account) {
            if (! $account->is_active || $account->deleted_at !== null) {
                $this->fail($field, 'Choose an active account of this clinic.');
            }
        }
        if ($from->legal_entity_id !== $to->legal_entity_id) {
            $this->fail('to_account_id', 'Choose two accounts of the same legal entity.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  'create'|'update'  $action
     * @return array{from_account_id: int, to_account_id: int, from_amount: string, to_amount: string, from_currency_code: string, to_currency_code: string, exchange_rate_snapshot: string}
     */
    private function validated(User $actor, Clinic $clinic, array $data, string $action): array
    {
        $fromId = (int) $data['from_account_id'];
        $toId = (int) $data['to_account_id'];
        if ($fromId === $toId) {
            $this->fail('to_account_id', 'Choose two different accounts.');
        }
        [$from, $to] = $this->accounts($clinic, $fromId, $toId);
        abort_unless($this->policy->covers($this->policy->scope($actor, $clinic, $action), $from->branch_id, $to->branch_id), 403);
        $this->assertUsable($from, $to);

        $sent = $this->rounded($from->currency_code, (string) $data['from_amount'], 'from_amount');
        $same = $from->currency_code === $to->currency_code;
        $given = isset($data['to_amount']) ? (string) $data['to_amount'] : null;
        if ($same) {
            $received = $sent;
            if ($given !== null && ! $this->rounded($to->currency_code, $given, 'to_amount')->isEqualTo($sent)) {
                $this->fail('to_amount', 'Accounts in one currency receive exactly the amount sent.');
            }
        } else {
            if ($given === null) {
                $this->fail('to_amount', 'Enter the amount received.');
            }
            $received = $this->rounded($to->currency_code, $given, 'to_amount');
        }
        $rate = $same ? BigDecimal::one()->toScale(10) : $received->dividedBy($sent, 10, RoundingMode::HalfUp);
        if (! $rate->isPositive() || $rate->isGreaterThanOrEqualTo('10000000000')) {
            $this->fail('to_amount', 'The two amounts give an exchange rate that cannot be stored.');
        }

        return [
            'from_account_id' => $fromId, 'to_account_id' => $toId, 'from_amount' => (string) $sent, 'to_amount' => (string) $received,
            'from_currency_code' => $from->currency_code, 'to_currency_code' => $to->currency_code, 'exchange_rate_snapshot' => (string) $rate,
        ];
    }

    private function rounded(string $currency, string $input, string $field): BigDecimal
    {
        $units = DB::table('currencies')->where('code', $currency)->value('minor_units');
        if ($units === null || (int) $units < 0 || (int) $units > 4) {
            $this->fail($field, 'Choose an active currency.');
        }
        $amount = BigDecimal::of($input)->toScale((int) $units, RoundingMode::HalfUp);
        if (! $amount->isPositive()) {
            $this->fail($field, 'Enter an amount greater than zero.');
        }

        return $amount->toScale(4);
    }

    /**
     * Refuse silent precision loss on SQLite's numeric storage.
     *
     * @param  array{from_amount: string, to_amount: string, exchange_rate_snapshot: string}  $values
     */
    private function assertStored(FinancialTransfer $transfer, array $values): void
    {
        $stored = FinancialTransfer::query()->where('clinic_id', $transfer->clinic_id)->findOrFail($transfer->id);
        foreach (['from_amount', 'to_amount'] as $field) {
            if ($stored->getAttribute($field) !== $values[$field]) {
                $this->fail($field, 'This amount cannot be stored exactly.');
            }
        }
        if ($stored->exchange_rate_snapshot !== $values['exchange_rate_snapshot']) {
            $this->fail('to_amount', 'The two amounts give an exchange rate that cannot be stored.');
        }
    }

    private function zone(Clinic $clinic, ?int $branch): string
    {
        $query = DB::table('clinic_branches')->where('clinic_id', $clinic->id);
        $zone = $branch === null ? $query->orderByDesc('is_main_branch')->orderBy('id')->value('time_zone') : $query->where('id', $branch)->value('time_zone');

        return $zone ?: 'UTC';
    }

    /** Numbers never repeat: rows are never deleted and the clinic is locked while one is taken. */
    private function nextNumber(Clinic $clinic): string
    {
        $last = FinancialTransfer::query()->where('clinic_id', $clinic->id)->where('transfer_no', 'like', 'TR-%')
            ->orderByRaw('length(transfer_no) desc')->orderByDesc('transfer_no')->value('transfer_no');
        $number = $last === null ? 1 : (int) substr((string) $last, 3) + 1;

        return 'TR-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * One locked transaction. A refusal is audited after the rollback so that the record is kept,
     * and database errors are replaced because they carry the bound amounts.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function guarded(User $actor, Clinic $clinic, string $event, ?int $id, callable $change): mixed
    {
        try {
            return DB::transaction(function () use ($clinic, $change): mixed {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();

                return $change();
            });
        } catch (ValidationException|QueryException $exception) {
            $this->audit->record('clinic.financial_transfer_'.$event.'_refused', 'financial_transfer', $id, $actor, 'failure', clinicId: $clinic->id);
            if ($exception instanceof QueryException) {
                throw ValidationException::withMessages(['transfer' => __('The transfer could not be saved.')]);
            }
            throw $exception;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function persist(FinancialTransfer $transfer): void
    {
        if (! $transfer->save()) {
            throw new RuntimeException('The transfer write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, FinancialTransfer $transfer, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.financial_transfer_'.$event, 'financial_transfer', $transfer->id, $actor, clinicId: $transfer->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
