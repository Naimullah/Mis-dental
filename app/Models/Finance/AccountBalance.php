<?php

namespace App\Models\Finance;

use Database\Factories\Finance\AccountBalanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Read projection. Each financial account id is globally unique and belongs to one clinic.
 *
 * @property int $clinic_id
 * @property int $financial_account_id
 * @property string $balance
 */
final class AccountBalance extends Model
{
    /** @use HasFactory<AccountBalanceFactory> */
    use HasFactory;

    protected $primaryKey = 'financial_account_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['balance' => 'decimal:4', 'updated_at' => 'immutable_datetime'];

    public function save(array $options = []): never
    {
        throw new LogicException('Account balances are maintained by AccountBalanceService.');
    }

    public function delete(): never
    {
        throw new LogicException('Account balances cannot be deleted.');
    }

    /** @param array<string, mixed> $extra */
    protected function incrementOrDecrement($column, $amount, $extra, $method): never
    {
        throw new LogicException('Account balances are maintained by AccountBalanceService.');
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): never
    {
        throw new LogicException('Account balances are maintained by AccountBalanceService.');
    }
}
