<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: one pending transfer for a legal entity that has two active accounts and no
 * transfer. Nothing is posted. Local and test SQLite only.
 */
final class FinancialTransferSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $accounts = DB::table('financial_accounts')->where('is_active', true)->whereNull('deleted_at')->orderBy('id')
            ->get(['id', 'clinic_id', 'legal_entity_id', 'currency_code'])
            ->groupBy(fn (object $account): string => $account->clinic_id.':'.$account->legal_entity_id);
        foreach ($accounts as $group) {
            if ($group->count() < 2) {
                continue;
            }
            [$from, $to] = [$group->values()[0], $group->values()[1]];
            if (DB::table('financial_transfers')->where('clinic_id', $from->clinic_id)->where('idempotency_key', 'demo-'.$from->id)->exists()) {
                continue;
            }
            $received = BigDecimal::of($from->currency_code === $to->currency_code ? '100' : '2')->toScale(4);
            DB::transaction(function () use ($from, $to, $received): void {
                $count = DB::table('financial_transfers')->where('clinic_id', $from->clinic_id)->count();
                $id = DB::table('financial_transfers')->insertGetId([
                    'clinic_id' => $from->clinic_id, 'transfer_no' => 'TR-'.str_pad((string) ($count + 1), 6, '0', STR_PAD_LEFT),
                    'from_account_id' => $from->id, 'to_account_id' => $to->id,
                    'from_amount' => '100.0000', 'from_currency_code' => $from->currency_code,
                    'to_amount' => (string) $received, 'to_currency_code' => $to->currency_code,
                    'exchange_rate_snapshot' => (string) $received->dividedBy('100', 10, RoundingMode::HalfUp),
                    'transferred_at' => now()->utc()->format('Y-m-d').' 00:00:00', 'idempotency_key' => 'demo-'.$from->id,
                ]);
                app(AuditTrail::class)->record('clinic.financial_transfer_created', 'financial_transfer', $id, null, source: 'console', clinicId: $from->clinic_id, scope: 'clinic');
            });
        }
    }
}
