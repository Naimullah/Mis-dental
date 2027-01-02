<?php

namespace Tests\Feature;

use App\Models\Clinics\ClinicSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicSettingSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_makes_one_valid_row_with_database_defaults_and_casts(): void
    {
        $this->ensureClinic(70);

        $setting = ClinicSetting::factory()->forClinic(70)->create();

        $this->assertSame(70, (int) $setting->clinic_id);
        $row = ClinicSetting::query()->where('clinic_id', 70)->sole();
        $this->assertFalse($row->online_booking_enabled);
        $this->assertFalse($row->cross_branch_patient_access_enabled);
        $this->assertTrue($row->require_patient_grant);
        $this->assertSame(0, $row->appointment_buffer_minutes);
        $this->assertSame('fdi', $row->default_dental_numbering_code);
        $this->assertSame('A4', $row->default_paper_size);
        $this->assertSame('fdi', $row->dentalNumberingSystem->code);
        $this->assertSame(70, $row->clinic->id);
    }

    public function test_one_row_per_clinic_and_the_protected_values_stay_protected(): void
    {
        $this->ensureClinic(71);
        $this->ensureClinic(72);
        $this->ensureClinic(73);
        ClinicSetting::factory()->forClinic(71)->sharingAcrossBranches()->create();
        ClinicSetting::factory()->forClinic(72)->create();

        $this->assertTrue(ClinicSetting::query()->where('clinic_id', 71)->sole()->cross_branch_patient_access_enabled);
        $this->assertFalse(ClinicSetting::query()->where('clinic_id', 72)->sole()->cross_branch_patient_access_enabled);

        foreach ([
            fn () => ClinicSetting::factory()->forClinic(71)->create(),
            fn () => ClinicSetting::factory()->forClinic(99999)->create(),
            fn () => ClinicSetting::factory()->forClinic(73)->state(['require_patient_grant' => false])->create(),
            fn () => ClinicSetting::factory()->forClinic(73)->state(['default_dental_numbering_code' => 'unknown'])->create(),
            fn () => ClinicSetting::factory()->forClinic(73)->state(['appointment_buffer_minutes' => 121])->create(),
            fn () => ClinicSetting::factory()->forClinic(73)->state(['default_paper_size' => 'A3'])->create(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertSame(2, ClinicSetting::query()->count());
            }
        }
    }
}
