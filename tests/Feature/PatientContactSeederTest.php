<?php

namespace Tests\Feature;

use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\Patients\DemoPatientSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PatientContactSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_demo_contacts_are_tenant_scoped_separate_from_patient_phones_and_repeatable(): void
    {
        app(RoleCatalog::class)->sync(true);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('code', 'platform_admin')->sole(), [
            'assigned_by' => $owner->id, 'assigned_at' => now(),
        ]);

        $this->seed(DemoPatientSeeder::class);
        $clinics = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id');
        $this->assertCount(2, $clinics);
        foreach ($clinics as $clinicId) {
            $patients = DB::table('patients')->where('clinic_id', $clinicId)->pluck('id');
            $this->assertCount(3, $patients);
            foreach ($patients as $patientId) {
                $key = ['clinic_id' => $clinicId, 'patient_id' => $patientId];
                $contact = DB::table('patient_contacts')->where($key)->sole();
                $this->assertSame('relative', $contact->contact_type);
                $this->assertSame('other_relative', $contact->relationship);
                $this->assertTrue((bool) $contact->is_primary && (bool) $contact->is_emergency);
                $this->assertNull($contact->deleted_at);
                $phone = DB::table('patient_communication_methods')->where($key)->where('method_type', 'phone')->sole();
                $this->assertTrue(filled($contact->phone_e164) && $contact->phone_e164 !== $phone->normalized_value);
            }
        }

        $ids = DB::table('patient_contacts')->orderBy('id')->pluck('id')->all();
        $this->assertCount(6, $ids);
        $this->seed(DemoPatientSeeder::class);
        $this->assertSame($ids, DB::table('patient_contacts')->orderBy('id')->pluck('id')->all());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
