<?php

namespace Database\Seeders\MedicalConditions;

use App\Models\MedicalConditions\MedicalCondition;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MedicalConditionTranslationSeeder extends Seeder
{
    // Legacy labels are candidates for clinical review. They are staged only for conditions that
    // are still inactive, never overwrite an existing row, and are not published by this seeder.
    private const CANDIDATES = [
        'DIABETES' => ['en' => 'Diabetes', 'fa-AF' => 'دیابت', 'ps-AF' => 'د شکر ناروغي'],
        'HYPERTENSION' => ['en' => 'High blood pressure', 'fa-AF' => 'فشار خون بلند', 'ps-AF' => 'د وینې لوړ فشار'],
        'ASTHMA' => ['en' => 'Asthma', 'fa-AF' => 'آسم', 'ps-AF' => 'سالنډي'],
        'HEART_DISEASE' => ['en' => 'Heart disease', 'fa-AF' => 'بیماری قلبی', 'ps-AF' => 'د زړه ناروغي'],
    ];

    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            foreach (self::CANDIDATES as $code => $labels) {
                $condition = MedicalCondition::where('code', $code)->where('is_active', false)->first();
                if ($condition === null) {
                    continue;
                }

                foreach ($labels as $locale => $name) {
                    $exists = DB::table('medical_condition_translations')
                        ->where(['condition_id' => $condition->getKey(), 'locale_code' => $locale])->exists();
                    $known = DB::table('locales')->where('code', $locale)->exists();
                    if ($exists || ! $known) {
                        continue;
                    }

                    DB::table('medical_condition_translations')->insert([
                        'condition_id' => $condition->getKey(),
                        'locale_code' => $locale,
                        'display_name' => $name,
                    ]);
                    $audit->record('medical_condition_translation.created', 'medical_condition_translation',
                        $condition->getKey(), source: 'console');
                }
            }
        });
    }
}
