<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * Make sure a draft clinic with this id exists, for tests that need a clinic-owned
     * record (roles.clinic_id must point at a real clinic since P05.01). Reuses an existing
     * language as the clinic default, or adds English if there is none.
     */
    protected function ensureClinic(int $id): void
    {
        if (DB::table('clinics')->where('id', $id)->exists()) {
            return;
        }

        $locale = DB::table('locales')->orderBy('code')->value('code');
        if ($locale === null) {
            DB::table('locales')->insert(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
            $locale = 'en';
        }

        DB::table('clinics')->insert([
            'id' => $id,
            'code' => 'TEST-'.$id,
            'name' => 'Test clinic '.$id,
            'facility_type' => 'dental_clinic',
            'ownership_type' => 'private',
            'status' => 'draft',
            'default_locale_code' => $locale,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
