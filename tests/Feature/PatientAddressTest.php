<?php

namespace Tests\Feature;

use App\Models\Patients\Patient;
use App\Models\Patients\PatientAddress;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use Database\Seeders\Patients\DemoPatientAddressSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

final class PatientAddressTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const GRANTS = [
        P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_ADDRESSES, P::MANAGE_PATIENT_ADDRESSES,
    ];

    private array $f;

    private int $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-12-20 10:00:00');
        $this->f = $this->fixture(51, true);
        $this->area = DB::table('administrative_areas')->insertGetId(['country_code' => 'AF', 'level_code' => 'province', 'canonical_name' => 'Sample', 'is_active' => true]);
        $this->actingAs($this->staff($this->f));
    }

    private function staff(array $f, array $grants = self::GRANTS): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'addr_'.$membership, 'name' => 'Addresses '.$membership, 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($grants as $code) {
            $permission = P::where('code', $code)->first() ?? P::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    private function url(array $f, ?int $patient = null): string
    {
        return '/clinics/'.$f['clinic'].'/branches/'.$f['branch'].'/patients/'.($patient ?? $f['patient']).'/addresses';
    }

    private function listUrl(array $f, string $query = ''): string
    {
        return '/clinics/'.$f['clinic'].'/branches/'.$f['branch'].'/patient-addresses'.$query;
    }

    private function data(array $override = []): array
    {
        return $override + ['address_type' => 'current', 'administrative_area_id' => $this->area,
            'city_or_locality' => 'Kabul', 'street_address' => 'Private street'];
    }

    private function row(array $override = []): array
    {
        return $override + ['clinic_id' => 51, 'patient_id' => $this->f['patient'], 'address_type' => 'current', 'country_code' => 'AF',
            'administrative_area_id' => $this->area, 'city_or_locality' => 'Kabul', 'street_address' => 'Private street',
            'valid_from' => '2026-12-20 10:00:00', 'created_at' => '2026-12-20 10:00:00'];
    }

    private function rejectedByDatabase(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted the write.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }

    public function test_each_category_keeps_one_address_in_use_and_every_change_is_audited(): void
    {
        foreach (PatientAddress::TYPES as $type) {
            $this->postJson($this->url($this->f), $this->data(['address_type' => $type]))->assertStatus(303);
        }
        $this->travel(1)->days();
        $this->postJson($this->url($this->f), $this->data(['street_address' => 'Second street']))->assertStatus(303);
        foreach (['home', 'work', 'present'] as $old) {
            $this->postJson($this->url($this->f), $this->data(['address_type' => $old]))->assertUnprocessable();
        }

        $this->assertSame(4, PatientAddress::count());
        $this->assertSame(3, PatientAddress::whereNull('valid_to')->count());
        $id = PatientAddress::whereNull('valid_to')->where('address_type', 'current')->value('id');
        $this->patchJson($this->url($this->f)."/$id/end")->assertStatus(303);
        $this->patchJson($this->url($this->f)."/$id/end")->assertNotFound();

        $events = DB::table('audit_logs')->where('entity_type', 'patient_address')->pluck('action')->countBy()->all();
        $this->assertEqualsCanonicalizing(['patient_address.created' => 4, 'patient_address.ended' => 2], $events);
        $audit = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Private street', 'Second street', 'permanent', 'mailing'] as $secret) {
            $this->assertStringNotContainsString($secret, $audit);
        }
        $this->assertArrayNotHasKey('street_address', PatientAddress::first()->toArray());
        $this->assertArrayNotHasKey('address_type', PatientAddress::first()->toArray());
    }

    public function test_rejected_input_is_not_kept_in_the_session(): void
    {
        $this->from('/')->post($this->url($this->f), $this->data(['administrative_area_id' => 999999]))->assertRedirect('/');
        $this->assertNull(session()->getOldInput('street_address'));
        $this->assertNull(session()->getOldInput('address_type'));
    }

    public function test_area_must_be_active_and_match_the_country(): void
    {
        DB::table('countries')->insert(['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true]);
        $this->rejectedByDatabase(fn () => DB::table('patient_addresses')->insert($this->row(['country_code' => 'PK'])));
        DB::table('administrative_areas')->where('id', $this->area)->update(['is_active' => false]);
        $this->postJson($this->url($this->f), $this->data())->assertUnprocessable();
        $this->assertSame(0, PatientAddress::count());
    }

    public function test_guards_survive_the_category_rebuild(): void
    {
        $this->rejectedByDatabase(fn () => DB::table('patient_addresses')->insert($this->row(['address_type' => 'home'])));
        DB::table('patient_addresses')->insert($this->row());
        $this->rejectedByDatabase(fn () => DB::table('patient_addresses')->insert($this->row()));
        $this->rejectedByDatabase(fn () => DB::table('patient_addresses')->update(['street_address' => 'Changed']));
        $this->rejectedByDatabase(fn () => DB::table('patient_addresses')->delete());
        $this->rejectedByDatabase(fn () => DB::table('administrative_areas')->where('id', $this->area)
            ->update(['is_active' => false, 'deleted_at' => '2026-12-20 10:00:00']));

        $triggers = DB::table('sqlite_master')->where('type', 'trigger')->where('sql', 'like', '%patient_addresses%')->pluck('name')->sort()->values()->all();
        $this->assertSame(['areas_patient_addresses_insert', 'areas_patient_addresses_update', 'areas_retain_patient_addresses',
            'prevent_address_replace', 'protect_patient_addresses', 'replace_patient_addresses', 'retain_patient_addresses'], $triggers);
        $indexes = DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'patient_addresses')->pluck('name')->sort()->values()->all();
        $this->assertSame(['current_patient_address', 'patient_address_area', 'patient_address_country_area', 'patient_address_history'], $indexes);
    }

    public function test_category_change_refuses_to_run_over_existing_addresses(): void
    {
        DB::table('patient_addresses')->insert($this->row());
        $migration = require database_path('migrations/patients/2026_12_31_210000_change_patient_address_categories.php');
        $this->expectExceptionMessage('while patient addresses exist');
        $migration->down();
    }

    public function test_another_clinics_patient_and_rows_are_rejected(): void
    {
        $other = $this->fixture(52, true);
        // Own branch URL with the other clinic's patient.
        $this->postJson($this->url($this->f, $other['patient']), $this->data())->assertNotFound();
        $this->rejectedByDatabase(fn () => DB::table('patient_addresses')->insert($this->row(['patient_id' => $other['patient']])));

        $this->postJson($this->url($this->f), $this->data())->assertStatus(303);
        $id = PatientAddress::value('id');
        $this->actingAs($this->staff($other));
        $this->get($this->listUrl($this->f))->assertForbidden();
        $this->postJson($this->url($this->f), $this->data())->assertForbidden();
        $this->patchJson($this->url($this->f)."/$id/end")->assertForbidden();
        $this->patchJson($this->url($other)."/$id/end")->assertNotFound();
        $this->get($this->listUrl($other))->assertDontSee('Private street')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('addresses.data', 0)->has('areas', 0));
        $this->assertNull(PatientAddress::value('valid_to'));
    }

    public function test_every_permission_is_required(): void
    {
        $this->postJson($this->url($this->f), $this->data())->assertStatus(303);
        foreach ([P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_ADDRESSES] as $missing) {
            $this->actingAs($this->staff($this->f, array_values(array_diff(self::GRANTS, [$missing]))));
            $this->get($this->listUrl($this->f))->assertForbidden();
            $this->postJson($this->url($this->f), $this->data())->assertForbidden();
        }
        $this->actingAs($this->staff($this->f, array_values(array_diff(self::GRANTS, [P::MANAGE_PATIENT_ADDRESSES]))));
        $this->get($this->listUrl($this->f))->assertOk();
        $this->postJson($this->url($this->f), $this->data())->assertForbidden();
        $this->patchJson($this->url($this->f).'/'.PatientAddress::value('id').'/end')->assertForbidden();
    }

    public function test_list_searches_filters_sorts_and_pages_without_searching_street_text(): void
    {
        $this->postJson($this->url($this->f), $this->data(['city_or_locality' => 'هرات']))->assertStatus(303);
        $this->postJson($this->url($this->f, $this->f['patient2']), $this->data(['address_type' => 'mailing', 'city_or_locality' => 'Balkh']))->assertStatus(303);
        $ids = fn (string $query) => $this->get($this->listUrl($this->f, $query))->assertOk()
            ->viewData('page')['props']['addresses']['data'];
        $numbers = fn (string $query) => array_column(json_decode(json_encode($ids($query)), true), 'patient_no');

        $this->assertSame(['PT-000001'], $numbers('?q='.urlencode('هرات')));
        $this->assertSame(['PT-000002'], $numbers('?q=balk'));
        $this->assertSame(['PT-000002'], $numbers('?q=000002'));
        $this->assertSame([], $numbers('?q=Private'));
        $this->assertSame([], $numbers('?q=%25'));
        $this->assertSame(['PT-000002'], $numbers('?type=mailing'));
        $this->assertSame([], $numbers('?state=ended'));
        $this->assertCount(2, $numbers('?state=in_use&area='.$this->area));
        $this->assertSame(['PT-000001', 'PT-000002'], $numbers('?sort=patient_no&dir=asc'));
        $this->assertSame(['PT-000002', 'PT-000001'], $numbers('?sort=patient_no&dir=desc'));
        $this->getJson($this->listUrl($this->f, '?sort=street_address'))->assertUnprocessable();

        for ($i = 0; $i < 20; $i++) {
            $this->postJson($this->url($this->f), $this->data())->assertStatus(303);
        }
        $this->get($this->listUrl($this->f, '?page=2'))->assertInertia(fn ($page) => $page
            ->component('clinic/patient-addresses/index')->has('addresses.data', 2)->where('addresses.last_page', 2));
        $this->get('/clinics/51/branches/'.$this->f['branch'].'/patients')->assertInertia(fn ($page) => $page
            ->where('patientNavigation.links.addresses.url', $this->listUrl($this->f)));
    }

    public function test_factory_and_demo_seeder(): void
    {
        $patient = Patient::findOrFail($this->f['patient3']);
        $made = PatientAddress::factory()->forPatient($patient)->inArea($this->area, 'AF')->create();
        $this->assertSame(51, $made->clinic_id);

        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientAddressSeeder::class);
        $this->seed(DemoPatientAddressSeeder::class);
        $this->assertSame(3, PatientAddress::count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'patient_address.created')->count());
    }
}
