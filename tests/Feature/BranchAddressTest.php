<?php

namespace Tests\Feature;

use App\Models\Branches\BranchAddress;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\BranchAddressService;
use App\Services\Clinics\ClinicService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

/**
 * T02.02 — Branch Addresses database acceptance tests.
 *
 * Tests run against isolated SQLite :memory:.
 */
class BranchAddressTest extends TestCase
{
    use RefreshDatabase;

    private int $clinicId;

    private User $owner;

    private int $otherClinicId;

    private int $branchId;

    private int $secondBranchId;

    private int $otherBranchId;

    private int $afAreaId;

    private int $pkAreaId;

    protected function setUp(): void
    {
        parent::setUp();

        // Never execute these fixtures on the live database.
        $this->assertTrue(app()->environment('testing'));

        $database = DB::connection()->getConfig('database');
        if (DB::getDriverName() === 'pgsql') {
            $this->assertMatchesRegularExpression('/\At0202_acceptance_[a-f0-9]{12}\z/', $database);
            $this->assertSame('127.0.0.1', DB::connection()->getConfig('host'));
        } else {
            $this->assertSame(':memory:', $database);
        }

        $this->withoutVite();

        DB::table('locales')->insert([
            [
                'code' => 'en',
                'english_name' => 'English',
                'text_direction' => 'LTR',
                'is_active' => true,
            ],
            [
                'code' => 'fa-AF',
                'english_name' => 'Dari',
                'text_direction' => 'RTL',
                'is_active' => true,
            ],
        ]);

        DB::table('countries')->insert([
            [
                'iso2' => 'AF',
                'iso3' => 'AFG',
                'english_name' => 'Afghanistan',
                'is_active' => true,
            ],
            [
                'iso2' => 'PK',
                'iso3' => 'PAK',
                'english_name' => 'Pakistan',
                'is_active' => true,
            ],
        ]);

        $owner = User::factory()->create();
        $this->owner = $owner;

        config([
            'role-permissions.owner_user_id' => $owner->id,
        ]);

        $clinics = app(ClinicService::class);

        $this->clinicId = $clinics->create($owner, [
            'code' => 'T0202-ONE',
            'name' => 'Test Clinic One',
            'facility_type' => 'dental_clinic',
            'ownership_type' => 'private',
            'default_locale_code' => 'en',
        ])->id;

        $this->otherClinicId = $clinics->create($owner, [
            'code' => 'T0202-TWO',
            'name' => 'Test Clinic Two',
            'facility_type' => 'dental_clinic',
            'ownership_type' => 'private',
            'default_locale_code' => 'en',
        ])->id;

        $this->branchId = $this->makeBranch(
            $this->clinicId,
            'KABUL',
            'AF'
        );

        $this->secondBranchId = $this->makeBranch(
            $this->clinicId,
            'SECOND',
            'AF'
        );

        $this->otherBranchId = $this->makeBranch(
            $this->otherClinicId,
            'LAHORE',
            'PK'
        );

        $this->afAreaId = $this->makeArea(
            'AF',
            'Kabul'
        );

        $this->pkAreaId = $this->makeArea(
            'PK',
            'Punjab'
        );
    }

    public function test_http_listing_is_scoped_paginated_and_validated(): void
    {
        $path = "/platform/tenants/clinics/{$this->clinicId}/branches/{$this->branchId}/addresses";
        $otherPath = "/platform/tenants/clinics/{$this->clinicId}/branches/{$this->secondBranchId}/addresses";
        $input = ['address_type' => 'operating', 'administrative_area_id' => $this->afAreaId, 'city_or_locality' => 'Kabul', 'street_address' => 'Garden Street'];
        $this->get($path)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
        $clinicUser = User::factory()->create();
        DB::table('users')->where('id', $clinicUser->id)->update(['scope' => 'clinic']);
        $clinicUser->refresh();
        $clinicPath = "/clinic/{$this->clinicId}/branches/{$this->branchId}/addresses";
        $this->actingAs($clinicUser)->get($clinicPath)->assertForbidden();
        $this->post($clinicPath, $input)->assertForbidden();
        $this->actingAs($this->owner)->from($path);
        $this->postJson($path, [...$input, 'unknown' => true])->assertUnprocessable()->assertJsonValidationErrors('unknown');
        $this->postJson($path, ['address_type' => 'operating', 'city_or_locality' => 'Kabul', 'street_address' => 'Garden Street'])
            ->assertUnprocessable()->assertJsonValidationErrors('administrative_area_id');
        $this->postJson($path, ['address_type' => 'operating', 'administrative_area_id' => $this->afAreaId, 'city_or_locality' => 'Kabul'])
            ->assertUnprocessable()->assertJsonValidationErrors('street_address');
        $this->postJson($path, [...$input, 'latitude' => '34.5'])->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->post($path, [...$input, 'is_primary' => true])->assertRedirect($path)->assertSessionHasNoErrors();
        $id = BranchAddress::sole()->id;
        $this->post($otherPath, $input)->assertSessionHasNoErrors();
        $this->putJson($otherPath.'/'.$id, $input)->assertNotFound();
        $this->get("/platform/tenants/clinics/{$this->otherClinicId}/branches/{$this->branchId}/addresses")->assertNotFound();
        $this->delete($path.'/'.$id)->assertRedirect($path);
        $this->assertSoftDeleted('branch_addresses', ['id' => $id]);
        $this->get($path.'?state=deleted')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('addresses.total', 1)->where('addresses.data.0.deleted_at', fn ($value) => $value !== null));
        $this->post($path.'/'.$id.'/restore')->assertRedirect($path);
        $this->assertDatabaseHas('branch_addresses', ['id' => $id, 'deleted_at' => null]);

        for ($row = 1; $row <= 11; $row++) {
            DB::table('branch_addresses')->insert($this->row(['city_or_locality' => sprintf('Place %02d', $row), 'is_primary' => false]));
        }
        $this->get($path.'?q=Garden&primary=yes&type=operating&area='.$this->afAreaId)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('platform/tenants/clinics/branches/addresses/index')
                ->has('addresses.data', 1)->where('addresses.data.0.id', $id)
                ->where('branchAddressesUrl', $path));
        $this->get($path.'?q=Place&primary=no&sort=city_or_locality&dir=desc&per_page=10&page=2')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('addresses.total', 11)->has('addresses.data', 1)
                ->where('addresses.data.0.city_or_locality', 'Place 01')
                ->where('addresses.prev_page_url', fn ($url) => str_contains($url, 'primary=no')));
    }

    public function test_clinic_branch_permission_grants_only_the_assigned_branch(): void
    {
        $clinicUser = User::factory()->create();
        DB::table('users')->where('id', $clinicUser->id)->update(['scope' => 'clinic']);
        $clinicUser->refresh();
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => $this->clinicId,
            'code' => 'branch_address_manager',
            'name' => 'Branch address manager',
            'scope' => 'clinic',
            'is_system' => false,
        ]);
        $viewId = DB::table('permissions')->insertGetId([
            'code' => Permission::VIEW_BRANCH_ADDRESSES_SCOPED,
            'description' => 'View branch addresses in permitted branches.',
            'sensitivity' => 'high',
        ]);
        $manageId = DB::table('permissions')->insertGetId([
            'code' => Permission::MANAGE_BRANCH_ADDRESSES_SCOPED,
            'description' => 'Manage branch addresses in permitted branches.',
            'sensitivity' => 'high',
        ]);
        DB::table('role_permissions')->insert([
            ['role_id' => $roleId, 'permission_id' => $viewId],
            ['role_id' => $roleId, 'permission_id' => $manageId],
        ]);
        $membershipId = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $this->clinicId,
            'branch_id' => $this->branchId,
            'user_id' => $clinicUser->id,
            'starts_at' => now()->subMinute(),
            'ends_at' => null,
            'status' => 'active',
            'is_primary' => false,
            'created_at' => now(),
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membershipId,
            'role_id' => $roleId,
            'assigned_by' => $this->owner->id,
            'assigned_at' => now(),
        ]);

        $path = "/clinic/{$this->clinicId}/branches/{$this->branchId}/addresses";
        $input = ['address_type' => 'operating', 'administrative_area_id' => $this->afAreaId,
            'city_or_locality' => 'Kabul', 'street_address' => 'Garden Street'];
        $this->actingAs($clinicUser)->get($path)->assertOk();
        $this->post($path, $input)->assertRedirect($path)->assertSessionHasNoErrors();
        $address = BranchAddress::query()->sole();
        $this->put($path.'/'.$address->id, [...$input, 'street_address' => 'Market Street'])
            ->assertRedirect($path)->assertSessionHasNoErrors();
        $this->assertSame('Market Street', $address->fresh()->street_address);

        $otherBranchPath = "/clinic/{$this->clinicId}/branches/{$this->secondBranchId}/addresses";
        $this->get($otherBranchPath)->assertForbidden();
        $this->put($otherBranchPath.'/'.$address->id, $input)->assertNotFound();
    }

    public function test_factory_uses_the_supplied_tenant_branch_and_area(): void
    {
        $address = BranchAddress::factory()
            ->forBranch($this->clinicId, $this->branchId)
            ->inAdministrativeArea($this->afAreaId)
            ->create();

        $this->assertSame($this->clinicId, $address->clinic_id);
        $this->assertSame($this->branchId, $address->branch_id);
        $this->assertSame($this->afAreaId, $address->administrative_area_id);
    }

    public function test_restore_rejects_a_conflicting_primary_address(): void
    {
        $service = app(BranchAddressService::class);
        $input = ['address_type' => 'operating', 'administrative_area_id' => $this->afAreaId,
            'city_or_locality' => 'Kabul', 'street_address' => 'First Street', 'is_primary' => true];
        $removed = $service->create($this->owner, $this->clinicId, $this->branchId, $input);
        $service->delete($this->owner, $this->clinicId, $this->branchId, $removed->id);
        $current = $service->create($this->owner, $this->clinicId, $this->branchId, [...$input, 'street_address' => 'Second Street']);

        try {
            $service->restore($this->owner, $this->clinicId, $this->branchId, $removed->id);
            $this->fail('Expected restore to reject a conflicting primary address.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('is_primary', $exception->errors());
        }

        $this->assertSoftDeleted('branch_addresses', ['id' => $removed->id]);
        $this->assertTrue($current->fresh()->is_primary);
    }

    public function test_country_guard_rejects_parent_country_changes_without_rewriting_addresses(): void
    {
        $address = DB::table('branch_addresses')->insertGetId($this->row());
        $branch = DB::table('clinic_branches')->where('id', $this->branchId);
        $this->assertRejected(fn () => $branch->update(['country_iso2' => 'PK']), 'changing branch country with an address');
        $this->assertDatabaseHas('branch_addresses', ['id' => $address, 'branch_id' => $this->branchId, 'administrative_area_id' => $this->afAreaId]);
    }

    public function test_service_replaces_details_and_keeps_primary_and_audit_writes_atomic(): void
    {
        $service = app(BranchAddressService::class);
        $input = ['address_type' => 'operating', 'administrative_area_id' => $this->afAreaId, 'city_or_locality' => '  Kabul  ', 'street_address' => 'Private address text', 'is_primary' => true];
        $first = $service->create($this->owner, $this->clinicId, $this->branchId, [...$input, 'postal_code' => '123']);
        $second = $service->create($this->owner, $this->clinicId, $this->branchId, [...$input, 'administrative_area_id' => $this->afAreaId]);
        $other = $service->create($this->owner, $this->clinicId, $this->secondBranchId, $input);
        $this->assertSame('Kabul', $first->city_or_locality);
        $this->assertFalse($first->fresh()->is_primary);
        $this->assertTrue($second->is_primary);
        $this->assertTrue($other->is_primary);
        $service->update($this->owner, $this->clinicId, $this->branchId, $second->id, [...$input, 'street_address' => 'Changed Street']);
        $service->update($this->owner, $this->clinicId, $this->branchId, $second->id, [...$input, 'street_address' => 'Changed Street']);
        $this->assertSame($this->afAreaId, $second->fresh()->administrative_area_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.address_updated')->where('entity_id', (string) $second->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.address_created', 'actor_id' => $this->owner->id,
            'clinic_id' => $this->clinicId, 'entity_id' => (string) $second->id]);
        $this->assertStringNotContainsString('Private address text', DB::table('audit_logs')->get()->toJson());

        config(['audit.key' => null, 'app.key' => null]);
        try {
            $service->create($this->owner, $this->clinicId, $this->branchId, $input);
            $this->fail('Expected the audit to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('An audit signing key is required.', $exception->getMessage());
        }
        $this->assertDatabaseCount('branch_addresses', 3);
        $this->assertTrue($second->fresh()->is_primary);
    }

    public function test_service_rejects_invalid_state_and_scopes_identity(): void
    {
        $service = app(BranchAddressService::class);
        $data = ['address_type' => 'delivery', 'administrative_area_id' => $this->afAreaId, 'city_or_locality' => 'Kabul', 'street_address' => 'Green Gate Road', 'landmark' => 'Green Gate'];
        $address = $service->create($this->owner, $this->clinicId, $this->branchId, $data);
        foreach ([
            fn () => $service->create($this->owner, $this->otherClinicId, $this->branchId, $data),
            fn () => $service->update($this->owner, $this->clinicId, $this->secondBranchId, $address->id, $data),
            fn () => $service->create($this->owner, $this->clinicId, PHP_INT_MAX, $data),
            fn () => $service->create($this->owner, PHP_INT_MAX, $this->branchId, $data),
        ] as $write) {
            try {
                $write();
                $this->fail('Expected a scoped record lookup to fail.');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([
            'unknown' => ['unknown' => 'value'],
            'branch_id' => ['branch_id' => $this->secondBranchId],
            'administrative_area_id' => ['administrative_area_id' => $this->pkAreaId],
        ] as $field => $extra) {
            try {
                $service->create($this->owner, $this->clinicId, $this->branchId, [...$data, ...$extra]);
                $this->fail('Expected validation to reject the write.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        DB::table('administrative_areas')->where('id', $this->afAreaId)->update(['is_active' => false]);
        $activeAreaId = $this->makeArea('AF', 'Kandahar');
        foreach ([
            [fn () => $service->create($this->owner, $this->clinicId, $this->branchId, [...$data, 'administrative_area_id' => $this->afAreaId]), 'administrative_area_id'],
            [fn () => $service->create($this->owner, $this->clinicId, $this->makeBranch($this->clinicId, 'NO-COUNTRY', null), [...$data, 'administrative_area_id' => $activeAreaId]), 'branch_id'],
        ] as [$write, $field]) {
            try {
                $write();
                $this->fail('Expected validation to reject the write.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        DB::table('administrative_areas')->where('id', $this->afAreaId)->update(['is_active' => true]);
        DB::table('clinic_branches')->where('id', $this->branchId)->update(['status' => 'closed']);
        DB::table('clinics')->where('id', $this->otherClinicId)->update(['status' => 'closed']);
        foreach ([[$this->clinicId, $this->branchId], [$this->otherClinicId, $this->otherBranchId]] as [$clinic, $branch]) {
            try {
                $service->create($this->owner, $clinic, $branch, $data);
                $this->fail('Expected a closed record to reject the write.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('status', $exception->errors(), json_encode($exception->errors()));
            }
        }
        $this->assertDatabaseCount('branch_addresses', 1);
    }

    private function makeBranch(
        int $clinicId,
        string $code,
        ?string $country
    ): int {
        return DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinicId,
            'code' => $code,
            'name' => $code.' Branch',
            'country_iso2' => $country,
            'status' => 'draft',
            'is_main_branch' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeArea(
        string $country,
        string $name
    ): int {
        return DB::table('administrative_areas')->insertGetId([
            'country_code' => $country,
            'parent_id' => null,
            'level_code' => 'province',
            'area_code' => null,
            'canonical_name' => $name,
            'is_active' => true,
        ]);
    }

    private function row(array $overrides = []): array
    {
        return [
            'clinic_id' => $this->clinicId,
            'branch_id' => $this->branchId,
            'administrative_area_id' => $this->afAreaId,
            'address_type' => 'operating',
            'city_or_locality' => 'Kabul',
            'district_or_neighborhood' => null,
            'street_address' => 'Street 1',
            'building_name' => null,
            'postal_code' => null,
            'landmark' => null,
            'directions' => null,
            'latitude' => null,
            'longitude' => null,
            'is_primary' => false,
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ];
    }

    /**
     * Assert that a database constraint rejects a write.
     */
    private function assertRejected(
        callable $write,
        string $description
    ): void {
        try {
            DB::transaction($write);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail(
            "Database accepted invalid operation: {$description}"
        );
    }

    public function test_schema_has_17_proposed_columns_and_soft_delete_marker(): void
    {
        $this->assertSame([
            'id',
            'clinic_id',
            'branch_id',
            'administrative_area_id',
            'address_type',
            'city_or_locality',
            'district_or_neighborhood',
            'street_address',
            'building_name',
            'postal_code',
            'landmark',
            'directions',
            'latitude',
            'longitude',
            'is_primary',
            'created_at',
            'updated_at',
            'deleted_at',
        ], Schema::getColumnListing('branch_addresses'));

        if (DB::getDriverName() === 'sqlite') {
            $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        }
        $foreignKey = collect(Schema::getForeignKeys('branch_addresses'))->firstWhere('foreign_table', 'clinic_branches');
        $this->assertSame(['clinic_id', 'branch_id'], $foreignKey['columns']);
        $this->assertSame(['clinic_id', 'id'], $foreignKey['foreign_columns']);

        $tenantAreaIndex = collect(Schema::getIndexes('branch_addresses'))
            ->firstWhere('name', 'branch_addresses_clinic_branch_area_idx');
        $this->assertSame(['clinic_id', 'branch_id', 'administrative_area_id'], $tenantAreaIndex['columns']);

        $this->assertContains(
            'branch_addresses_primary_unique',
            array_column(
                Schema::getIndexes('branch_addresses'),
                'name'
            )
        );

    }

    public function test_valid_address_and_optional_postal_code(): void
    {
        $id = DB::table('branch_addresses')->insertGetId(
            $this->row([
                'postal_code' => null,
                'is_primary' => true,
                'latitude' => 34.500000,
                'longitude' => 69.200000,
            ])
        );

        $address = BranchAddress::findOrFail($id);

        $this->assertSame(
            $this->clinicId,
            $address->clinic_id
        );

        $this->assertSame(
            $this->branchId,
            $address->branch_id
        );

        $this->assertNull($address->postal_code);

        $this->assertTrue($address->is_primary);

        $this->assertSame('operating', $address->address_type);

        $this->assertNotNull($address->created_at);

        $this->assertNotNull($address->updated_at);
    }

    public function test_composite_fk_prevents_cross_clinic_addresses(): void
    {
        $cases = [
            'unknown clinic' => [
                'clinic_id' => 999999,
            ],
            'unknown branch' => [
                'branch_id' => 999999,
            ],
            'branch belongs to another clinic' => [
                'branch_id' => $this->otherBranchId,
                'administrative_area_id' => null,
            ],
            'clinic does not own branch' => [
                'clinic_id' => $this->otherClinicId,
                'administrative_area_id' => null,
            ],
        ];

        foreach ($cases as $name => $overrides) {
            $this->assertRejected(
                fn () => DB::table('branch_addresses')
                    ->insert($this->row($overrides)),
                $name
            );
        }

        $this->assertDatabaseCount('branch_addresses', 0);
    }

    public function test_rejects_foreign_country_administrative_area(): void
    {
        $this->assertRejected(
            fn () => DB::table('branch_addresses')->insert(
                $this->row([
                    'administrative_area_id' => $this->pkAreaId,
                ])
            ),
            'administrative area from Pakistan on Afghan branch'
        );

        $id = DB::table('branch_addresses')->insertGetId(
            $this->row()
        );

        $this->assertRejected(
            fn () => DB::table('branch_addresses')
                ->where('id', $id)
                ->update([
                    'administrative_area_id' => $this->pkAreaId,
                ]),
            'changing an existing address to foreign area'
        );

        $this->assertDatabaseHas('branch_addresses', [
            'id' => $id,
            'administrative_area_id' => $this->afAreaId,
        ]);
    }

    public function test_country_guards_protect_parent_records(): void
    {
        DB::table('branch_addresses')->insert(
            $this->row()
        );

        $this->assertRejected(
            fn () => DB::table('clinic_branches')
                ->where('id', $this->branchId)
                ->update([
                    'country_iso2' => 'PK',
                ]),
            'changing branch country with linked Afghan area'
        );

        $this->assertRejected(
            fn () => DB::table('administrative_areas')
                ->where('id', $this->afAreaId)
                ->update([
                    'country_code' => 'PK',
                ]),
            'changing area country against branch country'
        );
    }

    public function test_only_one_primary_address_per_branch(): void
    {
        DB::table('branch_addresses')->insert(
            $this->row([
                'is_primary' => true,
            ])
        );

        $this->assertRejected(
            fn () => DB::table('branch_addresses')->insert(
                $this->row([
                    'address_type' => 'entrance',
                    'is_primary' => true,
                ])
            ),
            'second primary address on same branch'
        );

        // Secondary address on the same branch is allowed.
        DB::table('branch_addresses')->insert(
            $this->row([
                'address_type' => 'entrance',
                'is_primary' => false,
            ])
        );

        // A different branch can have its own primary.
        DB::table('branch_addresses')->insert(
            $this->row([
                'branch_id' => $this->secondBranchId,
                'is_primary' => true,
            ])
        );

        $this->assertDatabaseCount('branch_addresses', 3);
    }

    public function test_database_rejects_invalid_field_values(): void
    {
        $cases = [
            'invalid address type' => [
                'address_type' => 'head_office',
            ],
            'blank city' => [
                'city_or_locality' => '  ',
            ],
            'missing city' => [
                'city_or_locality' => null,
            ],
            'blank street' => [
                'street_address' => '  ',
            ],
            'blank postal code' => [
                'postal_code' => '  ',
            ],
            'blank district' => [
                'district_or_neighborhood' => '  ',
            ],
            'blank building name' => [
                'building_name' => '  ',
            ],
            'blank landmark' => [
                'landmark' => '  ',
            ],
            'blank directions' => [
                'directions' => '  ',
            ],
            'missing location details' => [
                'street_address' => null,
                'landmark' => null,
                'directions' => null,
            ],
            'latitude too high' => [
                'latitude' => 91,
                'longitude' => 69,
            ],
            'latitude too low' => [
                'latitude' => -91,
                'longitude' => 69,
            ],
            'longitude too high' => [
                'latitude' => 34,
                'longitude' => 181,
            ],
            'longitude too low' => [
                'latitude' => 34,
                'longitude' => -181,
            ],
            'latitude without longitude' => [
                'latitude' => 34,
            ],
            'longitude without latitude' => [
                'longitude' => 69,
            ],
            'invalid primary flag' => [
                'is_primary' => 2,
            ],
            'unknown administrative area' => [
                'administrative_area_id' => 999999,
            ],
        ];

        foreach ($cases as $name => $overrides) {
            $this->assertRejected(
                fn () => DB::table('branch_addresses')
                    ->insert($this->row($overrides)),
                $name
            );
        }

        $this->assertDatabaseCount('branch_addresses', 0);
    }

    public function test_all_approved_address_types_are_accepted(): void
    {
        foreach (
            ['operating', 'entrance', 'delivery'] as $type
        ) {
            DB::table('branch_addresses')->insert(
                $this->row([
                    'address_type' => $type,
                    'is_primary' => false,
                ])
            );
        }

        $this->assertDatabaseCount('branch_addresses', 3);
    }

    public function test_referenced_parents_cannot_be_deleted(): void
    {
        DB::table('branch_addresses')->insert(
            $this->row()
        );

        $this->assertRejected(
            fn () => DB::table('clinic_branches')
                ->where('id', $this->branchId)
                ->delete(),
            'deleting a referenced branch'
        );

        $this->assertRejected(
            fn () => DB::table('administrative_areas')
                ->where('id', $this->afAreaId)
                ->delete(),
            'deleting a referenced administrative area'
        );

        $this->assertRejected(
            fn () => DB::table('clinics')
                ->where('id', $this->clinicId)
                ->delete(),
            'deleting a referenced clinic'
        );
    }

    public function test_eloquent_prevents_branch_identity_change(): void
    {
        $id = DB::table('branch_addresses')->insertGetId(
            $this->row()
        );

        $address = BranchAddress::findOrFail($id);

        $address->branch_id = $this->secondBranchId;

        $this->expectException(LogicException::class);

        $address->save();
    }

    /**
     * Security regression test.
     *
     * A direct SQL write must not be able to transfer
     * an existing address to another valid branch.
     *
     * This may initially fail: the current migration
     * has FK checks but no address-identity trigger.
     */
    public function test_database_prevents_reassigning_address_identity(): void
    {
        $id = DB::table('branch_addresses')->insertGetId(
            $this->row()
        );

        $this->assertRejected(
            fn () => DB::table('branch_addresses')
                ->where('id', $id)
                ->update([
                    'branch_id' => $this->secondBranchId,
                ]),
            'moving an address to another valid branch'
        );

        $this->assertDatabaseHas('branch_addresses', [
            'id' => $id,
            'branch_id' => $this->branchId,
        ]);
    }
}
