<?php

namespace App\Models\ExchangeRates;

use Database\Factories\ExchangeRates\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Table 145: 1 unit of the base currency is worth `exchange_rate` units of the quote currency.
 * Written through ExchangeRates; archived, never deleted.
 *
 * @property int $id
 * @property string $base_currency_code
 * @property string $quote_currency_code
 * @property string $exchange_rate
 * @property string $rate_date
 * @property string $source_name
 * @property string|null $deleted_at
 */
final class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['exchange_rate' => 'decimal:10'];
    }

    protected static function newFactory(): ExchangeRateFactory
    {
        return ExchangeRateFactory::new();
    }
}
