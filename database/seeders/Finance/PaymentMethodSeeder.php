<?php

namespace Database\Seeders\Finance;

use App\Models\Finance\PaymentMethod;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PaymentMethodSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            foreach (PaymentMethod::PROTECTED_METHODS as $code => $name) {
                if (PaymentMethod::withTrashed()->whereKey($code)->exists()) {
                    continue;
                }

                $method = new PaymentMethod(['english_name' => $name, 'is_active' => true]);
                $method->code = $code;
                if (! $method->save()) {
                    throw new \RuntimeException('Payment method seed failed.');
                }
                $audit->record('payment_method.created', 'payment_method', $code, source: 'console');
            }
        });
    }
}
