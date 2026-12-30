<?php

namespace App\Services\ExchangeRates;

use App\Models\ExchangeRates\ExchangeRate;
use App\Models\Users\User;
use App\Policies\ExchangeRatePolicy;
use App\Services\Audit\MasterDataAudit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes for exchange rates. Nothing is inferred: no inverse rate and no rate from a locale. Every change and its
 * audit record, with the old values, share one transaction; a refused write is recorded outside it.
 */
final class ExchangeRates
{
    private const FIELDS = ['base_currency_code', 'quote_currency_code', 'exchange_rate', 'rate_date', 'source_name'];

    private const DUPLICATE = 'A rate from this source already exists for these currencies on this date.';

    public function __construct(private readonly ExchangeRatePolicy $policy, private readonly MasterDataAudit $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): ExchangeRate
    {
        $this->policy->authorize($actor, 'create');

        return $this->write(null, function () use ($data): ExchangeRate {
            $values = $this->validated($data, null);
            $rate = new ExchangeRate;
            $rate->forceFill($values);
            $changes = [];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [null, $values[$field]];
            }
            $this->save($rate, 'created', $changes);
            $this->assertStored($rate, $values['exchange_rate']);

            return $rate;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, int $id, array $data): void
    {
        $this->policy->authorize($actor, 'update');

        $this->write($id, function () use ($id, $data): ExchangeRate {
            $rate = ExchangeRate::withTrashed()->lockForUpdate()->findOrFail($id);
            if ($rate->trashed()) {
                $this->fail('rate', 'Restore this rate before editing it.');
            }
            $values = $this->validated($data, $rate);
            $changes = [];
            foreach (self::FIELDS as $field) {
                $old = (string) $rate->getAttribute($field);
                if ($old !== $values[$field]) {
                    $changes[$field] = [$old, $values[$field]];
                }
            }
            if ($changes !== []) {
                $rate->forceFill($values);
                $this->save($rate, 'updated', $changes);
                $this->assertStored($rate, $values['exchange_rate']);
            }

            return $rate;
        });
    }

    public function archive(User $actor, int $id): void
    {
        $this->policy->authorize($actor, 'archive');

        $this->write($id, function () use ($id): ExchangeRate {
            $rate = ExchangeRate::withTrashed()->lockForUpdate()->findOrFail($id);
            if ($rate->trashed()) {
                $this->fail('rate', 'This rate is already archived.');
            }
            $protected = config('exchange_rates.protected_codes');
            if (in_array($rate->id, config('exchange_rates.held_ids'), true)
                || in_array($rate->base_currency_code, $protected, true)
                || in_array($rate->quote_currency_code, $protected, true)
                || $this->hasDependents($rate->id)) {
                $this->fail('rate', 'This exchange rate is protected or in use.');
            }
            $rate->forceFill(['deleted_at' => now()->utc()->format('Y-m-d H:i:s')]);
            $this->save($rate, 'archived', null);

            return $rate;
        });
    }

    /** Check declared references, including archived children. Transfer snapshots have no rate FK. */
    private function hasDependents(int $id): bool
    {
        $references = DB::getDriverName() === 'sqlite'
            ? DB::select(<<<'SQL'
                SELECT t.name AS child_table, fk."from" AS child_column
                FROM sqlite_master t JOIN pragma_foreign_key_list(t.name) fk
                WHERE t.type = 'table' AND fk."table" = 'exchange_rates' COLLATE NOCASE
                  AND (fk."to" IS NULL OR fk."to" = 'id' COLLATE NOCASE)
                SQL)
            : DB::select(<<<'SQL'
                SELECT n.nspname || '.' || t.relname AS child_table, a.attname AS child_column
                FROM pg_constraint fk
                JOIN pg_class t ON t.oid = fk.conrelid
                JOIN pg_namespace n ON n.oid = t.relnamespace
                JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = fk.conkey[1]
                WHERE fk.contype = 'f' AND fk.confrelid = 'exchange_rates'::regclass
                SQL);
        foreach ($references as $reference) {
            if (DB::table($reference->child_table)->where($reference->child_column, $id)->exists()) {
                return true;
            }
        }

        return false;
    }

    public function restore(User $actor, int $id): void
    {
        $this->policy->authorize($actor, 'restore');

        $this->write($id, function () use ($id): ExchangeRate {
            $rate = ExchangeRate::withTrashed()->lockForUpdate()->findOrFail($id);
            if (! $rate->trashed()) {
                $this->fail('rate', 'This rate is not archived.');
            }
            $this->requireActive($rate->base_currency_code, 'rate');
            $this->requireActive($rate->quote_currency_code, 'rate');
            $this->requireUnique($rate->only(self::FIELDS), $rate->id, 'rate');
            $rate->forceFill(['deleted_at' => null]);
            $this->save($rate, 'restored', null);

            return $rate;
        });
    }

    /** The last date a rate may carry: today where the day starts first, so no local "today" is refused. */
    public static function latestDate(): string
    {
        return now('Pacific/Kiritimati')->toDateString();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{base_currency_code: string, quote_currency_code: string, exchange_rate: string, rate_date: string, source_name: string}
     */
    private function validated(array $data, ?ExchangeRate $current): array
    {
        $base = (string) $data['base_currency_code'];
        $quote = (string) $data['quote_currency_code'];
        if ($base === $quote) {
            $this->fail('quote_currency_code', 'Choose two different currencies.');
        }
        // A currency retired later may stay on a rate that already uses it.
        if ($current?->base_currency_code !== $base) {
            $this->requireActive($base, 'base_currency_code');
        }
        if ($current?->quote_currency_code !== $quote) {
            $this->requireActive($quote, 'quote_currency_code');
        }
        $rate = BigDecimal::of((string) $data['exchange_rate']);
        if (! $rate->isPositive()) {
            $this->fail('exchange_rate', 'Enter a rate above zero.');
        }
        if ((string) $data['rate_date'] > self::latestDate()) {
            $this->fail('rate_date', 'A rate cannot be dated in the future.');
        }
        $source = trim((string) $data['source_name']);
        if ($source === '') {
            $this->fail('source_name', 'Enter the source of this rate.');
        }
        $values = [
            'base_currency_code' => $base, 'quote_currency_code' => $quote,
            'exchange_rate' => (string) $rate->toScale(10, RoundingMode::Unnecessary),
            'rate_date' => (string) $data['rate_date'], 'source_name' => $source,
        ];
        $this->requireUnique($values, $current?->id, 'source_name');

        return $values;
    }

    private function requireActive(string $code, string $field): void
    {
        if (! DB::table('currencies')->where('code', $code)->where('is_active', true)->exists()) {
            $this->fail($field, 'Choose an active currency.');
        }
    }

    /** @param array<string, mixed> $values */
    private function requireUnique(array $values, ?int $except, string $field): void
    {
        $taken = ExchangeRate::query()->where('base_currency_code', $values['base_currency_code'])
            ->where('quote_currency_code', $values['quote_currency_code'])->where('rate_date', $values['rate_date'])
            ->whereRaw('lower(source_name) = lower(?)', [$values['source_name']])
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))->exists();
        if ($taken) {
            $this->fail($field, self::DUPLICATE);
        }
    }

    /** Refuse silent precision loss on SQLite's numeric storage. */
    private function assertStored(ExchangeRate $rate, string $expected): void
    {
        if (ExchangeRate::query()->findOrFail($rate->id)->exchange_rate !== $expected) {
            $this->fail('exchange_rate', 'This rate cannot be stored exactly.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}>|null $changes */
    private function save(ExchangeRate $rate, string $event, ?array $changes): void
    {
        $this->audit->save($rate, 'exchange_rate', $event, $changes);
    }

    /** @param Closure(): ExchangeRate $operation */
    private function write(?int $id, Closure $operation): ExchangeRate
    {
        try {
            return DB::transaction($operation);
        } catch (ValidationException $exception) {
            $this->audit->refused('exchange_rate', $id ?? 0);
            throw $exception;
        } catch (UniqueConstraintViolationException) {
            $this->audit->refused('exchange_rate', $id ?? 0);
            $this->fail('source_name', self::DUPLICATE);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
