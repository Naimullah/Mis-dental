<?php

namespace Database\Seeders;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GenderSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'unknown' => 'Unknown'] as $code => $name) {
                if (! DB::table('genders')->where('code', $code)->exists()) {
                    DB::table('genders')->insert(['code' => $code, 'english_name' => $name, 'is_active' => true]);
                    app(AuditTrail::class)->record('gender.created', 'gender', $code, source: 'console');
                }
            }
        });
    }
}
