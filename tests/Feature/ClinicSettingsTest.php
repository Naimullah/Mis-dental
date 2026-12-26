<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Clinics\ClinicService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-settings';

    private const INPUT = [
        'online_booking_enabled' => true,
        'patient_portal_enabled' => true,
        'appointment_buffer_minutes' => 15,
        'default_dental_numbering_code' => 'universal',
        'default_paper_size' => 'Letter',
    ];

    public function test_backfill_and_database_constraints(): void
    {
        $this->ensureClinic(50);
        $migration = require database_path('migrations/clinics/2026_11_29_020000_create_clinic_settings_table.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseHas('clinic_settings', [
            'clinic_id' => 50, 'require_patient_grant' => true, 'cross_branch_patient_access_enabled' => false,
            'default_dental_numbering_code' => 'fdi', 'default_paper_size' => 'A4',
        ]);

        $row = DB::table('clinic_settings')->where('clinic_id', 50);
        foreach ([
            fn () => (clone $row)->update(['require_patient_grant' => false]),
            fn () => (clone $row)->update(['cross_branch_patient_access_enabled' => true]),
            fn () => (clone $row)->update(['appointment_buffer_minutes' => 121]),
            fn () => (clone $row)->update(['default_paper_size' => 'A3']),
            fn () => (clone $row)->update(['default_dental_numbering_code' => 'unknown']),
            fn () => (clone $row)->update(['clinic_id' => 99999]),
            fn () => DB::table('clinic_settings')->insert(['clinic_id' => 50, 'created_at' => now(), 'updated_at' => now()]),
            fn () => DB::table('clinics')->where('id', 50)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_settings', 1);
            }
        }
    }

    public function test_clinic_creation_initializes_settings_and_updates_are_validated_and_audited(): void
    {
        $this->withoutVite();
        $this->ensureClinic(50);
        $owner = User::factory()->create();
        // Creating a clinic needs the maintenance ability; it is withdrawn again below.
        config(['role-permissions.owner_user_id' => $owner->id]);
        $clinic = app(ClinicService::class)->create($owner, [
            'code' => 'SETTINGS-CLINIC', 'name' => 'Settings Clinic',
            'facility_type' => 'dental_clinic', 'ownership_type' => 'private',
            'default_locale_code' => Clinic::findOrFail(50)->default_locale_code,
        ]);
        $record = $clinic->settings()->sole();
        $this->assertSame('fdi', $record->default_dental_numbering_code);
        $path = self::URL.'/'.$clinic->id;
        config(['role-permissions.owner_user_id' => null]);
        $this->get($path)->assertRedirect(route('login'));
        $this->actingAs($owner)->get($path)->assertForbidden();
        $this->put($path, self::INPUT)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);

        $this->get(self::URL.'?q=SETTINGS')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinic-settings/index')->has('clinics.data', 1));
        $this->get($path)->assertInertia(fn (Assert $page) => $page
            ->where('canManage', true)->where('settings.require_patient_grant', true));
        $this->putJson($path, [...self::INPUT, 'clinic_id' => 50, 'require_patient_grant' => false, 'cross_branch_patient_access_enabled' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors(['clinic_id', 'require_patient_grant', 'cross_branch_patient_access_enabled']);
        $this->putJson($path, [...self::INPUT, 'appointment_buffer_minutes' => 121, 'default_paper_size' => 'A3'])
            ->assertUnprocessable()->assertJsonValidationErrors(['appointment_buffer_minutes', 'default_paper_size']);
        $this->putJson($path, [...self::INPUT, 'default_dental_numbering_code' => 'palmer'])
            ->assertUnprocessable()->assertJsonValidationErrors('default_dental_numbering_code');
        $this->put($path, self::INPUT)->assertRedirect($path);
        $this->put($path, self::INPUT)->assertRedirect($path);
        $this->assertDatabaseHas('clinic_settings', ['clinic_id' => $clinic->id, ...self::INPUT]);
        $this->assertDatabaseMissing('clinic_settings', ['clinic_id' => 50]);
        $this->assertSame(1, DB::table('audit_logs')->where([
            'action' => 'clinic.settings_updated', 'clinic_id' => $clinic->id,
            'entity_id' => (string) $record->id, 'actor_id' => $owner->id,
        ])->count());
        $this->patchJson('/platform/master-data/tooth-numbering-systems/universal/status', ['is_active' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');
        app(ClinicService::class)->close($owner, $clinic->id);
        $this->putJson($path, self::INPUT)->assertUnprocessable()->assertJsonValidationErrors('status');
    }
}
