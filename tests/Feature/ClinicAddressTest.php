<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicAddress;
use App\Models\Users\User;
use App\Services\Clinics\ClinicAddressService;
use App\Services\Clinics\ClinicService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** T01.04 clinic addresses: head office and correspondence only. */
class ClinicAddressTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-addresses';

    private User $owner;

    private int $area;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(70);
        $this->ensureClinic(71);
        foreach (['AF' => 'Afghanistan', 'PK' => 'Pakistan'] as $iso => $name) {
            DB::table('countries')->updateOrInsert(['iso2' => $iso], ['english_name' => $name, 'is_active' => true]);
        }
        $this->area = $this->makeArea('AF', 'Kabul');
    }

    private function makeArea(string $country, string $name, bool $active = true): int
    {
        return DB::table('administrative_areas')->insertGetId([
            'country_code' => $country, 'parent_id' => null, 'level_code' => 'province',
            'area_code' => null, 'canonical_name' => $name, 'is_active' => $active,
        ]);
    }

    private function input(array $override = []): array
    {
        return [
            'address_type' => 'head_office', 'country_code' => 'AF', 'administrative_area_id' => $this->area,
            'locality_name' => 'Kabul City', 'street_address' => 'Street 1', ...$override,
        ];
    }

    private function row(array $override = []): array
    {
        return ['clinic_id' => 70, 'country_code' => 'AF', 'address_type' => 'head_office', 'locality_name' => 'Kabul',
            'street_address' => 'Street 1', 'created_at' => now(), ...$override];
    }

    public function test_database_constraints(): void
    {
        $id = DB::table('clinic_addresses')->insertGetId($this->row());
        DB::table('clinic_addresses')->where('id', $id)->update(['street_address' => 'Street 2', 'latitude' => 34.5, 'longitude' => 69.2]);

        foreach ([
            fn () => DB::table('clinic_addresses')->insert($this->row()),
            fn () => DB::table('clinic_addresses')->insert($this->row(['address_type' => 'branch'])),
            fn () => DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'locality_name' => '  '])),
            fn () => DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'country_code' => 'ZZ'])),
            fn () => DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'administrative_area_id' => 99999])),
            fn () => DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'country_code' => 'PK', 'administrative_area_id' => $this->area])),
            fn () => DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'latitude' => 91, 'longitude' => 0])),
            fn () => DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'latitude' => 10])),
            fn () => DB::table('clinic_addresses')->where('id', $id)->update(['clinic_id' => 71]),
            fn () => DB::table('clinic_addresses')->where('id', $id)->update(['id' => 999]),
            fn () => DB::table('clinic_addresses')->where('id', $id)->update(['created_at' => now()->addDay()]),
            fn () => DB::table('clinic_addresses')->where('id', $id)->delete(),
            fn () => DB::table('clinics')->where('id', 70)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_addresses', 1);
            }
        }

        DB::table('clinic_addresses')->insert($this->row(['clinic_id' => 71, 'administrative_area_id' => $this->area, 'latitude' => 34.5, 'longitude' => 69.2]));
        DB::table('clinic_addresses')->insert($this->row(['address_type' => 'correspondence']));
        $this->assertDatabaseCount('clinic_addresses', 3);
    }

    public function test_the_model_refuses_delete_and_moving(): void
    {
        $address = app(ClinicAddressService::class)->save($this->owner, Clinic::findOrFail(70), null, $this->input());
        $this->assertNotNull($address->created_at);

        $address->clinic_id = 71;
        try {
            $address->save();
            $this->fail('The model accepted moving an address.');
        } catch (LogicException) {
            $this->assertSame(70, (int) DB::table('clinic_addresses')->where('id', $address->id)->value('clinic_id'));
        }

        $this->expectException(LogicException::class);
        $address->delete();
    }

    public function test_create_and_edit_are_validated_audited_and_unique_per_type(): void
    {
        $this->post(self::URL.'/70', $this->input())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->post(self::URL.'/70', $this->input())->assertForbidden();

        $this->actingAs($this->owner);
        $this->post(self::URL.'/70', $this->input(['building' => '  Block A  ', 'postal_code' => '1001', 'latitude' => '34.5', 'longitude' => '69.2']))
            ->assertRedirect();
        $address = ClinicAddress::query()->sole();
        $this->assertSame('Block A', $address->building);
        $this->assertSame(70, $address->clinic_id);
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'clinic.address_created', 'clinic_id' => 70, 'actor_id' => $this->owner->id, 'entity_id' => (string) $address->id])->count());

        $this->postJson(self::URL.'/70', $this->input())->assertUnprocessable()->assertJsonValidationErrors('address_type');
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'correspondence', 'country_code' => 'PK']))
            ->assertUnprocessable()->assertJsonValidationErrors('administrative_area_id');
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'correspondence', 'administrative_area_id' => $this->makeArea('AF', 'Old', false)]))
            ->assertUnprocessable()->assertJsonValidationErrors('administrative_area_id');
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'branch']))->assertUnprocessable()->assertJsonValidationErrors('address_type');
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'correspondence', 'locality_name' => '', 'street_address' => "Bad\u{202E}"]))
            ->assertUnprocessable()->assertJsonValidationErrors(['locality_name', 'street_address']);
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'correspondence', 'latitude' => '95', 'longitude' => '0']))
            ->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'correspondence', 'latitude' => '10']))
            ->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->postJson(self::URL.'/70', $this->input(['address_type' => 'correspondence', 'clinic_id' => 71, 'created_at' => '2000-01-01']))
            ->assertUnprocessable()->assertJsonValidationErrors(['clinic_id', 'created_at']);
        $this->assertSame(1, ClinicAddress::count());

        $this->put(self::URL.'/70/'.$address->id, $this->input(['street_address' => 'Street 9']))->assertRedirect();
        $this->put(self::URL.'/70/'.$address->id, $this->input(['street_address' => 'Street 9']))->assertRedirect();
        $this->assertSame('Street 9', $address->fresh()->street_address);
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'clinic.address_updated', 'entity_id' => (string) $address->id])->count());
        $this->put(self::URL.'/71/'.$address->id, $this->input())->assertNotFound();

        $this->post(self::URL.'/71', $this->input(['address_type' => 'correspondence']))->assertRedirect();
        $this->put(self::URL.'/70/'.$address->id, $this->input(['address_type' => 'correspondence']))->assertRedirect();
        $this->assertSame(2, ClinicAddress::count());
    }

    public function test_a_closed_clinic_is_frozen(): void
    {
        $this->actingAs($this->owner);
        $this->post(self::URL.'/71', $this->input())->assertRedirect();
        $address = ClinicAddress::query()->sole();
        app(ClinicService::class)->close($this->owner, 71);

        $this->putJson(self::URL.'/71/'.$address->id, $this->input(['street_address' => 'New']))
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson(self::URL.'/71', $this->input(['address_type' => 'correspondence']))
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('Street 1', $address->fresh()->street_address);
    }

    public function test_listing_search_filters_sorting_and_no_delete_route(): void
    {
        $this->actingAs($this->owner);
        $this->post(self::URL.'/70', $this->input(['locality_name' => 'Alpha', 'postal_code' => '1001']))->assertRedirect();
        $this->post(self::URL.'/71', $this->input(['locality_name' => 'Beta', 'country_code' => 'PK', 'administrative_area_id' => null, 'address_type' => 'correspondence']))->assertRedirect();

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinic-addresses/index')->where('addresses.total', 2)
            ->where('addresses.data.0.locality_name', 'Alpha')->where('canManage', true)->has('types', 2));
        $this->get(self::URL.'?q=1001')->assertInertia(fn (Assert $page) => $page->where('addresses.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('addresses.total', 0));
        $this->get(self::URL.'?country=PK')->assertInertia(fn (Assert $page) => $page->where('addresses.data.0.locality_name', 'Beta'));
        $this->get(self::URL.'?type=head_office&clinic=70')->assertInertia(fn (Assert $page) => $page->where('addresses.total', 1));
        $this->get(self::URL.'?sort=locality_name&dir=desc')->assertInertia(fn (Assert $page) => $page->where('addresses.data.0.locality_name', 'Beta'));
        $this->get(self::URL.'?sort=id;drop&per_page=7')->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'locality_name')->where('filters.per_page', 25));

        $this->delete(self::URL.'/70/1')->assertStatus(405);
    }

    public function test_area_lookup_returns_only_active_areas_of_the_country(): void
    {
        $this->makeArea('AF', 'Closed area', false);
        $this->makeArea('PK', 'Punjab');
        $this->actingAs($this->owner);

        $this->getJson(self::URL.'/areas?country=AF')->assertOk()->assertJsonCount(1)->assertJsonPath('0.canonical_name', 'Kabul');
        $this->getJson(self::URL.'/areas?country=af')->assertUnprocessable();
        $this->getJson(self::URL.'/areas')->assertUnprocessable();
    }
}
