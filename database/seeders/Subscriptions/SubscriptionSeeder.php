<?php

namespace Database\Seeders\Subscriptions;

use Illuminate\Database\Seeder;
use Database\Seeders\Clinics\ClinicStructureSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 5: subscription plans (activated), Afghanistan prices, translations and one confirmed
 * subscription per demo clinic with its "assigned" event.
 * plan_entitlements is NOT seeded: config/plan_features.php has no approved feature codes yet.
 * Prices are placeholders. Subscriptions need a platform_admin user as actor; without one they are skipped.
 * Idempotent. Run with: php artisan db:seed --class="Database\Seeders\Subscriptions\SubscriptionSeeder"
 */
class SubscriptionSeeder extends Seeder
{
    /** code => [english, dari, pashto, monthly AFN, yearly AFN] */
    private const PLANS = [
        'BASIC' => ['Basic', 'پایه', 'بنسټیز', 3000, 30000],
        'STANDARD' => ['Standard', 'استاندارد', 'معیاري', 6000, 60000],
        'PREMIUM' => ['Premium', 'پریمیوم', 'پریمیم', 12000, 120000],
    ];

    public function run(): void
    {
        $this->call([ClinicStructureSeeder::class]);

        DB::transaction(function (): void {
            $ids = [];
            foreach (self::PLANS as $code => [$english, $dari, $pashto, $monthly, $yearly]) {
                $plan = DB::table('subscription_plans')->where('code', $code)->first();
                if ($plan === null) {
                    // Plans must be created as draft, then activated.
                    $id = DB::table('subscription_plans')->insertGetId(['code' => $code, 'name' => $english, 'status' => 'draft']);
                    foreach (['en' => $english, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $name) {
                        DB::table('subscription_plan_translations')->insertOrIgnore([
                            'plan_id' => $id, 'locale_code' => $locale, 'display_name' => $name,
                        ]);
                    }
                    foreach ([1 => $monthly, 12 => $yearly] as $months => $amount) {
                        DB::table('subscription_plan_prices')->insert([
                            'plan_id' => $id, 'country_code' => 'AF', 'currency_code' => 'AFN',
                            'billing_period_months' => $months, 'amount' => $amount, 'effective_from' => '2026-01-01',
                        ]);
                    }
                    DB::table('subscription_plans')->where('id', $id)->update(['status' => 'active']);
                } else {
                    $id = $plan->id;
                }
                $ids[$code] = $id;
            }

            $actor = DB::table('users')
                ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
            if ($actor === null) {
                $this->command?->warn('No platform_admin user found: clinic subscriptions were skipped.');

                return;
            }

            foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinicId) {
                if (DB::table('clinic_subscriptions')->where('clinic_id', $clinicId)->exists()) {
                    continue;
                }
                $subscriptionId = DB::table('clinic_subscriptions')->insertGetId([
                    'clinic_id' => $clinicId, 'plan_id' => $ids['STANDARD'], 'status' => 'confirmed',
                    'starts_at' => '2026-12-01 00:00:00', 'expires_at' => '2027-12-01 00:00:00', 'auto_renew' => false,
                    'created_at' => now()->format('Y-m-d H:i:s'),
                ]);
                DB::table('subscription_events')->insert([
                    'clinic_subscription_id' => $subscriptionId, 'event_type' => 'assigned', 'old_status' => null,
                    'new_status' => 'confirmed', 'actor_user_id' => $actor, 'reason' => 'Demo data seed',
                    'occurred_at' => now()->format('Y-m-d H:i:s'),
                ]);
            }
        });
    }
}
