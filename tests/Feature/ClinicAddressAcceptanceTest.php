<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicAddress;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicAddressService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** T01.04, sheet step 6: a valid create and update succeed and are audited; another clinic cannot link to or touch the record. */
class ClinicAddressAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/platform/tenants/clinic-addresses';

    private User $owner;

    private int $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(80);
        $this->ensureClinic(81);
        DB::table('countries')->updateOrInsert(['iso2' => 'AF'], ['english_name' => 'Afghanistan', 'is_active' => true]);
        $this->area = DB::table('administrative_areas')->insertGetId([
            'country_code' => 'AF', 'parent_id' => null, 'level_code' => 'province', 'area_code' => null,
            'canonical_name' => 'Kabul', 'is_active' => true,
        ]);
        $this->actingAs($this->owner);
    }

    private function clinicIdOf(int $addressId): int
    {
        return (int) DB::table('clinic_addresses')->where('id', $addressId)->value('clinic_id');
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return ['address_type' => 'head_office', 'country_code' => 'AF', 'administrative_area_id' => $this->area,
            'locality_name' => 'Kabul City', 'street_address' => 'Street 1', ...$override];
    }

    public function test_a_valid_create_and_update_succeed_and_each_is_audited_by_the_signed_actor(): void
    {
        $this->post(self::BASE.'/80', $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $address = ClinicAddress::query()->sole();
        $this->assertSame(80, $this->clinicIdOf($address->id));

        $this->put(self::BASE.'/80/'.$address->id, $this->input(['street_address' => 'Street 2']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_addresses', ['id' => $address->id, 'clinic_id' => 80, 'street_address' => 'Street 2']);

        $logs = AuditLog::where('entity_type', 'clinic_address')->orderBy('id')->get();
        $this->assertSame(['clinic.address_created', 'clinic.address_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame((string) $address->id, (string) $log->entity_id);
            $this->assertSame(80, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log), 'The audit entry is signed.');
        }
    }

    public function test_linking_another_clinics_record_is_rejected(): void
    {
        $address = app(ClinicAddressService::class)->save($this->owner, Clinic::findOrFail(80), null, $this->input());

        // The route itself is clinic-scoped: an address id that belongs to a different clinic 404s, never updates.
        $this->put(self::BASE.'/81/'.$address->id, $this->input(['street_address' => 'Hijacked']))->assertNotFound();
        $this->assertDatabaseHas('clinic_addresses', ['id' => $address->id, 'clinic_id' => 80, 'street_address' => 'Street 1']);

        // The model itself refuses to move an address to another clinic, whatever called it.
        $address->setAttribute('clinic_id', 81);
        try {
            $address->save();
            $this->fail('An address was linked to another clinic.');
        } catch (\LogicException $error) {
            $this->assertSame('A clinic address cannot move to another clinic.', $error->getMessage());
        }
        $this->assertSame(80, (int) DB::table('clinic_addresses')->where('id', $address->id)->value('clinic_id'));

        $logs = AuditLog::where('entity_type', 'clinic_address')->get();
        $this->assertCount(1, $logs, 'The rejected attempts left no extra audit record.');
    }

    public function test_another_clinic_cannot_read_or_change_the_row_through_the_app(): void
    {
        $address = app(ClinicAddressService::class)->save($this->owner, Clinic::findOrFail(80), null, $this->input());
        app(ClinicAddressService::class)->save($this->owner, Clinic::findOrFail(81), null, $this->input(['address_type' => 'correspondence']));

        $this->get(self::BASE.'?clinic=80')->assertInertia(fn ($page) => $page
            ->where('addresses.total', 1)->where('addresses.data.0.id', $address->id));

        $this->putJson(self::BASE.'/81/'.$address->id, $this->input(['street_address' => 'Reached from the wrong clinic']))
            ->assertNotFound();
        $this->assertDatabaseHas('clinic_addresses', ['id' => $address->id, 'street_address' => 'Street 1']);

        try {
            app(ClinicAddressService::class)->save($this->owner, Clinic::findOrFail(81), $address->id, $this->input());
            $this->fail('The service edited another clinic\'s address.');
        } catch (ModelNotFoundException) {
            // The service looks the address up scoped to the given clinic, so a cross-clinic id is simply not found.
        }
        $this->assertDatabaseHas('clinic_addresses', ['id' => $address->id, 'street_address' => 'Street 1']);
    }
}
