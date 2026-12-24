<?php

namespace Database\Seeders\Finance;

use App\Models\Finance\FinancialAccount;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: two fictional financial accounts for each demo clinic: a default cash box in AFN and a bank account
 * in USD, both of the legal entity of the clinic's main branch (the cash box is also tied to that branch). The
 * identifiers are plainly synthetic ("DEMO-...") and are stored encrypted. Local/testing only; idempotent by clinic
 * and code including archived accounts; a signed console audit per insert (ids only, never the identifier); the whole
 * batch rolls back if audit storage fails. Does nothing when the demo clinics or their legal entity are missing.
 * Run with: php artisan db:seed --class="Database\Seeders\Finance\DemoFinancialAccountSeeder"
 */
class DemoFinancialAccountSeeder extends Seeder
{
    /** [code, name, type, currency, identifier, default, branch-bound] */
    private const ACCOUNTS = [
        ['CASH-AFN', 'Demo cash box', 'cash', 'AFN', 'DEMO-CASH-0001', true, true],
        ['BANK-USD', 'Demo bank account', 'bank', 'USD', 'DEMO-BANK-000123456789', true, false],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo financial accounts may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('financial_accounts')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo financial accounts were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('clinic_branches.is_main_branch', 1)->whereNotNull('clinic_branches.legal_entity_id')
                ->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')
                ->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id', 'clinic_branches.legal_entity_id']);
            $now = now()->utc()->format('Y-m-d H:i:s');

            foreach ($branches as $branch) {
                foreach (self::ACCOUNTS as [$code, $name, $type, $currency, $identifier, $default, $bound]) {
                    if (FinancialAccount::withTrashed()->where(['clinic_id' => $branch->clinic_id, 'code' => $code])->exists()
                        || ! DB::table('currencies')->where('code', $currency)->exists()) {
                        continue;
                    }

                    $account = new FinancialAccount(['account_name' => $name, 'account_identifier_encrypted' => $identifier,
                        'is_default' => $default, 'allow_negative' => false, 'is_active' => true]);
                    $account->forceFill(['clinic_id' => $branch->clinic_id, 'legal_entity_id' => $branch->legal_entity_id,
                        'branch_id' => $bound ? $branch->branch_id : null, 'code' => $code, 'account_type' => $type,
                        'currency_code' => $currency, 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now]);
                    if (! $account->save()) {
                        throw new RuntimeException('Financial account seed failed.');
                    }
                    $audit->record('financial_account.created', 'financial_account', $account->getKey(),
                        source: 'console', clinicId: (int) $branch->clinic_id, scope: 'clinic');
                }
            }
        });
    }
}
