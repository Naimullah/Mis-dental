<?php

namespace Database\Seeders\MedicalConditions;

use App\Models\MedicalConditions\MedicalCondition;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MedicalConditionSeeder extends Seeder
{
    // Legacy labels are candidates for clinical review. Never publish or overwrite them here.
    private const CANDIDATES = [
        'DIABETES' => 'Diabetes',
        'HYPERTENSION' => 'High blood pressure',
        'ASTHMA' => 'Asthma',
        'HEART_DISEASE' => 'Heart disease',
    ];

    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            foreach (self::CANDIDATES as $code => $name) {
                if (MedicalCondition::withTrashed()->where('code', $code)->exists()) {
                    continue;
                }

                $condition = MedicalCondition::create(['code' => $code, 'name' => $name, 'is_active' => false]);
                $audit->record('medical_condition.created', 'medical_condition', $condition->getKey(), source: 'console');
            }
        });
    }
}
