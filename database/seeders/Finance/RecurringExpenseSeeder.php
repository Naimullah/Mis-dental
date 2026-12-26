<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: one monthly template for each clinic that has an active expense category
 * and no template yet. Local and test SQLite only.
 */
final class RecurringExpenseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (DB::table('clinics')->orderBy('id')->pluck('id') as $clinic) {
            $category = DB::table('expense_categories')->where('clinic_id', $clinic)->where('is_active', true)->orderBy('id')->value('id');
            $currency = DB::table('clinic_branches')->where('clinic_id', $clinic)->orderByDesc('is_main_branch')->orderBy('id')->value('currency_code');
            if ($category === null || $currency === null || DB::table('recurring_expenses')->where('clinic_id', $clinic)->exists()) {
                continue;
            }
            DB::transaction(function () use ($clinic, $category, $currency): void {
                $id = DB::table('recurring_expenses')->insertGetId([
                    'clinic_id' => $clinic, 'category_id' => $category, 'title' => 'Demo building rent', 'expected_amount' => '60000',
                    'currency_code' => $currency, 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'next_due_on' => '2026-02-01',
                ]);
                app(AuditTrail::class)->record('clinic.recurring_expense_created', 'recurring_expense', $id, null, source: 'console', clinicId: $clinic, scope: 'clinic');
            });
        }
    }
}
