<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionItem;
use App\Services\Audit\AuditTrail;
use App\Services\Prescriptions\PrescriptionEvidence;
use App\Services\Prescriptions\PrescriptionSafety;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Seeders\Prescriptions\DemoPrescriptionItemSeeder;
use Database\Seeders\Prescriptions\DemoPrescriptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class PrescriptionItemTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [
        Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PRESCRIPTIONS,
        Permission::CREATE_PRESCRIPTIONS, Permission::UPDATE_PRESCRIPTIONS, Permission::CANCEL_PRESCRIPTIONS,
        Permission::SIGN_PRESCRIPTIONS, Permission::PRINT_PRESCRIPTIONS, Permission::VIEW_PATIENT_ALLERGIES,
        Permission::VIEW_PATIENT_MEDICATIONS, Permission::VIEW_PRESCRIPTION_ITEMS,
        Permission::CREATE_PRESCRIPTION_ITEMS, Permission::UPDATE_PRESCRIPTION_ITEMS,
        Permission::VIEW_PRESCRIPTION_SAFETY_REVIEWS, Permission::VIEW_BRANCH_MEDICINES,
    ];

    private const LINE = [
        'medicine_name_snapshot' => 'Private synthetic item', 'strength' => '2 demo units',
        'dose' => '1 demo unit', 'route' => 'Fixture route', 'frequency' => 'Each demo interval',
        'duration' => '3 demo days', 'quantity' => '1.2345', 'quantity_unit' => 'demo unit',
        'instructions' => 'Private synthetic instructions',
    ];

    /** @return array{array<string,int>, mixed, string, string, array{version:string}} */
    private function draft(): array
    {
        [$f, $actor, $base, $draft] = $this->setupBranch();
        $id = $this->postJson($base, $draft)->assertCreated()->json('id');
        $url = "$base/$id";

        return [$f, $actor, $url, "$url/items", $this->version($url)];
    }

    public function test_schema_factory_retention_and_compound_tenant_key(): void
    {
        $migration = require database_path('migrations/prescriptions/2026_12_31_231000_create_prescription_items_table.php');
        $migration->down();
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'prescription_id', ...PrescriptionItem::FIELDS], Schema::getColumnListing('prescription_items'));
        $this->assertTrue(Schema::hasIndex('prescription_items', ['clinic_id', 'prescription_id']));
        [$f] = $this->draft();
        $other = $this->fixture(52, true);
        $foreign = Prescription::factory()->forPatient(52, $other['branch'], $other['patient'], $other['dentist'])->create();
        $parent = Prescription::where('clinic_id', 51)->sole();
        $item = PrescriptionItem::factory()->forPrescription($parent)->create();
        $this->assertTrue($item->prescription->is($parent));
        $this->assertArrayNotHasKey('medicine_name_snapshot', $item->toArray());
        $raw = $item->getAttributes();
        unset($raw['id']);
        $table = DB::table('prescription_items');
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO prescription_items SELECT * FROM prescription_items'));
        $this->rejected(fn () => $table->update(['prescription_id' => $foreign->id, 'clinic_id' => 52]));
        foreach ([['prescription_id' => $foreign->id], ['clinic_id' => 52], ['quantity' => 0], ['quantity' => 0.1],
            ['quantity' => 1000000000000000000], ['medicine_name_snapshot' => str_repeat('T', 221)], ['quantity_unit' => ' '],
            ['frequency' => null], ['instructions' => '']] as $fields) {
            $this->rejected(fn () => $table->insert($fields + $raw));
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_explicit_medicine_links_track_ingredient_changes_without_rewriting_text(): void
    {
        [, , , $items, $version] = $this->draft();
        $medicine = DB::table('medicines')->insertGetId(['code' => 'TEST-X', 'generic_name' => self::LINE['medicine_name_snapshot'], 'is_active' => true]);
        $ingredient = DB::table('ingredients')->insertGetId(['name' => 'Example ingredient']);
        $link = ['medicine_id' => $medicine, 'ingredient_id' => $ingredient];
        DB::table('medicine_ingredients')->insert($link);
        $data = ['medicine_id' => $medicine] + $version + self::LINE;
        $this->postJson($items, ['medicine_name_snapshot' => 'Another name'] + $data)->assertJsonValidationErrors('medicine_id');
        $id = $this->postJson($items, $data)->assertCreated()->json('id');
        $this->getJson($items)->assertJsonPath('items.0.medicine_id', $medicine);
        $safety = app(PrescriptionSafety::class);
        $row = Prescription::sole();
        $first = $safety->snapshot($row);
        $this->assertSame($ingredient, $first['catalog'][0]['ingredients'][0]['id']);
        DB::table('medicine_ingredients')->where($link)->update(['deleted_at' => now()->utc()->toDateTimeString()]);
        $second = $safety->snapshot($row);
        $this->assertNotSame($first['fingerprint'], $second['fingerprint']);
        $this->assertSame([], $second['catalog'][0]['ingredients']);
        $this->assertSame($first['items'], $second['items']);
        $this->putJson("$items/$id", $this->version($items) + ['medicine_name_snapshot' => 'Free text'] + self::LINE)->assertOk();
        $this->assertNull(PrescriptionItem::sole()->medicine_id);
    }

    public function test_authorized_crud_is_versioned_and_audited_without_clinical_content(): void
    {
        [$f, $actor, $url, $items, $version] = $this->draft();
        $this->getJson($items)->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('canCreate', true);
        $id = $this->postJson($items, $version + self::LINE)->assertCreated()->assertExactJson(['id' => 1])->json('id');
        $this->assertDatabaseHas('prescription_items', ['id' => $id, 'clinic_id' => 51, 'quantity' => 12345]);
        $this->assertNotSame($version, $this->version($url));
        $this->postJson($items, $version + self::LINE)->assertJsonValidationErrors('version');
        $this->putJson("$items/$id", $version + self::LINE)->assertJsonValidationErrors('version');
        $token = $this->version($items);
        $this->assertSame($token, $this->version($url));
        $this->putJson("$items/$id", $token + ['medicine_name_snapshot' => 'Updated synthetic item'] + self::LINE)
            ->assertOk()->assertExactJson(['id' => $id]);
        $this->getJson($items)->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('items.0.medicine_name_snapshot', 'Updated synthetic item')
            ->assertJsonPath('items.0.quantity', '1.2345')->assertJsonPath('items.0.quantity_unit', 'demo unit');
        $this->getJson($items.'?q=test')->assertUnprocessable();
        $this->patchJson("$url/sign", $this->version($url))->assertJsonValidationErrors('prescription');
        $this->getJson($url)->assertJsonMissingPath('items')->assertDontSee('Updated synthetic');
        $this->assertDatabaseHas('patient_access_events', ['clinic_id' => 51, 'patient_id' => $f['patient'], 'user_id' => $actor->id]);
        $logs = AuditLog::where('entity_type', 'prescription_item')->orderBy('id')->get();
        $this->assertSame(['prescription_item.created', 'prescription_item.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($actor->id, $log->actor_id);
        }
        $audit = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR);
        foreach (['Private synthetic', 'Updated synthetic', 'demo unit', '1.2345', 'Fixture route'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $audit);
        }
    }

    public function test_exact_quantities_local_digits_and_format_validation(): void
    {
        [, , , $items, $token] = $this->draft();
        foreach (['0', '-1', '+1', '0.0000', '1.00001', '100000000000000', '1e4', '1,234', 0.1, true] as $qty) {
            $this->postJson($items, $token + ['quantity' => $qty] + self::LINE)->assertJsonValidationErrors('quantity');
        }
        foreach (['strength' => '3', 'dose' => '0 units', 'frequency' => '5', 'duration' => '-3 days', 'quantity_unit' => '4',
            'route' => '2', 'medicine_name_snapshot' => str_repeat('a', 221), 'instructions' => "bad\u{202E}"] as $field => $value) {
            $this->postJson($items, $token + [$field => $value] + self::LINE)->assertJsonValidationErrors($field);
        }
        $this->postJson($items, $token + ['frequency' => '۰ times', 'dose' => '1e5'] + self::LINE)
            ->assertJsonValidationErrors(['frequency', 'dose']);
        $this->postJson($items, $token)->assertJsonValidationErrors(PrescriptionItem::FIELDS);
        foreach (['clinic_id', 'prescription_id', 'status', 'signed_by', 'id'] as $field) {
            $this->postJson($items, $token + [$field => 1] + self::LINE)->assertUnprocessable();
        }
        $this->assertDatabaseCount('prescription_items', 0);
        foreach (['0.0001', '99999999999999.9999', '۲٫۵', '1'] as $i => $value) {
            $this->postJson($items, $this->version($items) + ['quantity' => $value, 'dose' => '۱ واحد'] + self::LINE)->assertCreated();
            $this->getJson($items)->assertJsonPath("items.$i.quantity", ['0.0001', '99999999999999.9999', '2.5000', '1.0000'][$i])
                ->assertJsonPath("items.$i.dose", '۱ واحد');
        }
    }

    public function test_other_tenants_branches_and_unrelated_prescriptions_cannot_read_or_reparent_items(): void
    {
        [$f, $actor, $url, $items, $token] = $this->draft();
        $id = $this->postJson($items, $token + self::LINE)->assertCreated()->json('id');
        $other = $this->fixture(52, true);
        $foreign = $this->staff($other, true);
        $otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $neighbour = $this->staff(['branch' => $otherBranch] + $f);
        foreach ([$foreign, $neighbour, $this->staff($f, false, [])] as $outsider) {
            $this->actingAs($outsider)->getJson($items)->assertForbidden();
            $this->postJson($items, $token + self::LINE)->assertForbidden();
            $this->putJson("$items/$id", $token + self::LINE)->assertForbidden();
        }
        $foreignUrl = "/clinics/52/branches/{$other['branch']}/prescriptions/".basename($url).'/items';
        $this->actingAs($foreign)->getJson($foreignUrl)->assertNotFound();
        $this->postJson($foreignUrl, $token + self::LINE)->assertNotFound();
        $this->putJson("$foreignUrl/$id", $token + self::LINE)->assertNotFound();
        $this->actingAs($neighbour)->getJson("/clinics/51/branches/$otherBranch/prescriptions/".basename($url).'/items')->assertNotFound();
        $another = Prescription::factory()->forPatient(51, $f['branch'], $f['patient2'], $f['dentist'])->create();
        $anotherUrl = dirname($url)."/{$another->id}/items";
        $this->actingAs($actor)->getJson($anotherUrl)->assertJsonCount(0, 'items');
        $this->putJson("$anotherUrl/$id", $this->version($anotherUrl) + self::LINE)->assertNotFound();
        $this->assertDatabaseCount('prescription_items', 1);
    }

    public function test_item_grants_are_explicit_and_editing_requires_the_active_prescriber(): void
    {
        [$f, $actor, , $items, $token] = $this->draft();
        $this->actingAs($this->staff($f))->getJson($items)->assertOk()->assertJsonPath('canCreate', false);
        $this->postJson($items, $token + self::LINE)->assertForbidden();
        foreach ([Permission::VIEW_PRESCRIPTION_ITEMS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::UPDATE_PRESCRIPTIONS,
            Permission::CREATE_PRESCRIPTION_ITEMS] as $missing) {
            $viewer = $this->staff($f, true, array_values(array_diff(self::ALL, [$missing])));
            $this->actingAs($viewer)->postJson($items, $token + self::LINE)->assertForbidden();
            if (in_array($missing, [Permission::VIEW_PRESCRIPTION_ITEMS, Permission::VIEW_SENSITIVE_PATIENT_DATA], true)) {
                $this->getJson($items)->assertForbidden();
                $this->patchJson(dirname($items).'/sign', $token)->assertForbidden();
                $this->postJson(dirname($items).'/print', $token)->assertForbidden();
            }
        }
        DB::table('roles')->insert(['code' => 'rx_items', 'name' => 'Fixture', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['rx_items' => ['clinic.*']]]);
        $plan = app(RolePermissionMatrixSync::class)->sync(false, false);
        foreach (['view', 'create', 'update'] as $action) {
            $this->assertNotContains('rx_items:clinic.prescription_items.'.$action, $plan['add']);
        }
    }

    public function test_items_invalidate_review_and_integrate_with_synthetic_signing_without_enabling_live_issuance(): void
    {
        [$f, $actor, $url, $items, $token] = $this->draft();
        $first = $this->postJson($items, $token + self::LINE)->assertCreated()->json('id');
        $this->postJson($items, $this->version($items) + ['medicine_name_snapshot' => 'Another synthetic'] + self::LINE)->assertCreated();
        $evidence = new class extends PrescriptionEvidence
        {
            public array $decision;
            public function available(): bool
            {
                return true;
            }
            public function review(Prescription $prescription): ?array
            {
                return $this->decision;
            }
        };
        $this->app->instance(PrescriptionEvidence::class, $evidence);
        $fingerprint = function () use ($evidence) {
            $row = Prescription::sole();
            $lines = $evidence->items($row);
            $this->assertSame(['Private synthetic item', 'Another synthetic'], array_column($lines, 'medicine_name_snapshot'));

            return app(PrescriptionSafety::class)->fingerprint($row, $lines);
        };
        $evidence->decision = ['reviewed_by' => $actor->id, 'reviewed_at' => now()->utc()->toDateTimeString(),
            'blockers' => 0, 'fingerprint' => $fingerprint()];
        foreach (['second unit', 'demo unit'] as $unit) {
            $this->putJson("$items/$first", $this->version($items) + ['quantity_unit' => $unit] + self::LINE)->assertOk();
            $this->patchJson("$url/sign", $this->version($url))->assertJsonValidationErrors('prescription');
        }
        $evidence->decision['fingerprint'] = $fingerprint();
        $this->patchJson("$url/sign", $this->version($url))->assertOk();
        $this->postJson("$url/print", $this->version($url))->assertOk()->assertJsonPath('items.0.quantity_unit', 'demo unit');
        foreach (['signed', 'cancelled'] as $state) {
            if ($state === 'cancelled') {
                $this->patchJson("$url/cancel-signed", $this->version($url) + ['reason' => 'replaced'])->assertOk();
            }
            $this->getJson($items)->assertJsonPath('status', $state)->assertJsonCount(2, 'items')->assertJsonPath('canUpdate', false);
            $this->putJson("$items/$first", $this->version($items) + self::LINE)->assertJsonValidationErrors('item');
            $this->postJson($items, $this->version($items) + self::LINE)->assertJsonValidationErrors('item');
            $this->deleteJson("$items/$first")->assertStatus(405);
            $this->rejected(fn () => DB::table('prescription_items')->update(['dose' => 'altered']));
            $this->rejected(fn () => DB::table('prescription_items')->delete());
            $this->rejected(fn () => PrescriptionItem::factory()->forPrescription(Prescription::sole())->create());
        }
    }

    public function test_failed_audit_rolls_back_without_exposing_clinical_fields(): void
    {
        [, , , $items, $token] = $this->draft();
        DB::statement("CREATE TRIGGER fail_rx_item BEFORE INSERT ON audit_logs WHEN NEW.action = 'prescription_item.created' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->postJson($items, $token + self::LINE)->assertStatus(500)->assertDontSee('Private synthetic');
        $this->assertDatabaseCount('prescription_items', 0);
    }

    public function test_seeding_is_idempotent_and_restricted_to_synthetic_drafts(): void
    {
        $this->setupBranch();
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPrescriptionItemSeeder::class);
        $this->assertDatabaseCount('prescription_items', 0);
        $this->seed(DemoPrescriptionSeeder::class);
        $this->seed(DemoPrescriptionItemSeeder::class);
        $this->seed(DemoPrescriptionItemSeeder::class);
        $this->assertDatabaseCount('prescription_items', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'prescription_item.created']);
    }
}
