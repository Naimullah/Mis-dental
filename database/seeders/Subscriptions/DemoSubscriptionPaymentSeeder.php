<?php

namespace Database\Seeders\Subscriptions;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\SubscriptionPayments;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DemoSubscriptionPaymentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('Subscription payment fixtures require in-memory SQLite.');
        }
        $term = DB::table('clinic_subscriptions')->orderBy('id')->first();
        if (! $term) {
            throw new \LogicException('Seed a disposable subscription term first.');
        }
        $actor = User::findOrFail((int) config('role-permissions.owner_user_id'));
        app(SubscriptionPayments::class)->register($actor, Clinic::findOrFail((int) $term->clinic_id), $term->id, [
            'payment_reference' => 'DEMO-PENDING', 'amount' => '10', 'currency_code' => 'USD',
            'idempotency_key' => 'demo-subscription-payment',
        ]);
    }
}
