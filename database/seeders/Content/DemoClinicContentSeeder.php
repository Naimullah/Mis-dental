<?php

namespace Database\Seeders\Content;

use Database\Seeders\Patients\DemoPatientSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Step 7b: a welcome announcement and basic print templates for each demo clinic.
 * Local/testing environments only. Needs a platform_admin user as author; skipped without one.
 * Idempotent. Run with: php artisan db:seed --class="Database\Seeders\Content\DemoClinicContentSeeder"
 */
class DemoClinicContentSeeder extends Seeder
{
    private const TEXT = [
        'en' => ['Welcome', 'Welcome to our clinic. This is a demo announcement.'],
        'fa-AF' => ['خوش آمدید', 'به کلینیک ما خوش آمدید. این یک اطلاعیه نمونه است.'],
        'ps-AF' => ['ښه راغلاست', 'زموږ کلینیک ته ښه راغلاست. دا یو نمونه اعلان دی.'],
    ];

    private const TEMPLATES = ['PATIENT_RECEIPT' => 'Patient receipt', 'PRESCRIPTION' => 'Prescription'];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo clinic content may only be seeded in local or testing environments.');
        }

        $this->call(DemoPatientSeeder::class);

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo clinic content was skipped.');

            return;
        }

        DB::transaction(function () use ($actor): void {
            $now = now()->format('Y-m-d H:i:s');
            foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinicId) {
                foreach (self::TEMPLATES as $code => $name) {
                    if (! DB::table('document_templates')->where(['clinic_id' => $clinicId, 'code' => $code])->exists()) {
                        DB::table('document_templates')->insert([
                            'clinic_id' => $clinicId, 'code' => $code, 'name' => $name, 'is_active' => 1,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                }

                if (DB::table('announcement_posts')->where(['clinic_id' => $clinicId, 'title' => 'Welcome'])->exists()) {
                    continue;
                }
                $id = DB::table('announcement_posts')->insertGetId([
                    'clinic_id' => $clinicId, 'branch_id' => null, 'title' => self::TEXT['en'][0], 'body' => self::TEXT['en'][1],
                    'created_by' => $actor,
                ]);
                DB::table('announcement_posts')->where('clinic_id', $clinicId)->where('id', $id)
                    ->update(['status' => 'published', 'published_at' => $now]);
                foreach (self::TEXT as $locale => [$title, $body]) {
                    DB::table('announcement_translations')->insertOrIgnore([
                        'clinic_id' => $clinicId, 'announcement_id' => $id, 'locale_code' => $locale, 'title' => $title, 'body' => $body,
                    ]);
                }
            }
        });
    }
}
