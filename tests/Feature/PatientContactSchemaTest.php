<?php

namespace Tests\Feature;

use App\Enums\PatientContactRelationship;
use App\Enums\PatientContactType;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientContact;
use Database\Seeders\SyntheticPatientSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PatientContactSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'patient_contacts';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SyntheticPatientSeeder::class);
    }

    public function test_columns_empty_replay_and_populated_rollback_refusal(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'clinic_id', 'patient_id', 'contact_name', 'relationship', 'contact_type', 'phone_e164', 'email',
            'is_emergency', 'is_primary', 'created_at', 'updated_at', 'deleted_at',
        ], Schema::getColumnListing(self::TABLE));

        $migration = require database_path('migrations/patients/2026_12_13_000000_create_patient_contacts_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $migration->up();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        DB::table(self::TABLE)->insert($this->row());
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_references_are_restrictive_and_tenant_safe(): void
    {
        foreach (DB::select('PRAGMA foreign_key_list(patient_contacts)') as $key) {
            $this->assertSame('RESTRICT', $key->on_update);
            $this->assertSame('RESTRICT', $key->on_delete);
        }

        // A patient of one clinic can never be linked under another clinic.
        $other = Patient::query()->where('clinic_id', '<>', $this->patient()->clinic_id)->firstOrFail();
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => $other->id])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => 999999])));
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_domain_checks(): void
    {
        foreach ([
            ['contact_name' => '   '], ['contact_name' => null], ['contact_name' => str_repeat('a', 181)],
            ['relationship' => 'neighbour'], ['relationship' => null],
            ['contact_type' => 'personal'], ['contact_type' => null],
            ['phone_e164' => '0700123456'], ['phone_e164' => '+0123456789'], ['phone_e164' => '+93 700 123 456'],
            ['phone_e164' => '+9370012'], ['phone_e164' => '+9370012345678901'], ['phone_e164' => '+93700abc456'],
            ['email' => 'Upper@example.invalid'], ['email' => 'no-at-sign'], ['email' => ''],
            ['phone_e164' => null, 'email' => null],
            ['is_emergency' => 2], ['is_primary' => 2], ['is_emergency' => null], ['created_at' => null],
            ['is_primary' => 1, 'deleted_at' => now()],
        ] as $fields) {
            $this->reject(fn () => DB::table(self::TABLE)->insert($this->row($fields)));
        }
        $this->assertDatabaseCount(self::TABLE, 0);

        // Either way of reaching the contact is enough.
        DB::table(self::TABLE)->insert($this->row(['phone_e164' => null, 'email' => 'only@example.invalid']));
        DB::table(self::TABLE)->insert($this->row(['contact_name' => 'Phone Only', 'phone_e164' => '+93700123456']));
        $this->assertDatabaseCount(self::TABLE, 2);
    }

    public function test_duplicates_and_second_primary_are_refused_but_distinct_rows_are_allowed(): void
    {
        $id = DB::table(self::TABLE)->insertGetId($this->row(['is_primary' => 1]));

        // Same name (case and spacing aside) and same phone; same name and same email.
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['contact_name' => '  synthetic contact a '])));
        DB::table(self::TABLE)->insert($this->row(['contact_name' => 'Has Email', 'phone_e164' => null, 'email' => 'x@example.invalid']));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['contact_name' => 'HAS EMAIL', 'phone_e164' => null, 'email' => 'x@example.invalid'])));

        // A second live primary is refused, however it is written.
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['contact_name' => 'Other', 'phone_e164' => '+15550000002', 'is_primary' => 1])));
        $this->reject(fn () => DB::table(self::TABLE)->insertOrIgnore($this->row()));
        $this->reject(fn () => DB::statement('INSERT OR REPLACE INTO patient_contacts (id, clinic_id, patient_id, contact_name, relationship, contact_type, phone_e164, created_at, updated_at) SELECT id, clinic_id, patient_id, contact_name, relationship, contact_type, phone_e164, created_at, updated_at FROM patient_contacts WHERE id = ?', [$id]));

        // Same name with a different number, the same number under another name, and several emergency contacts are fine.
        DB::table(self::TABLE)->insert($this->row(['phone_e164' => '+15550000003', 'is_emergency' => 1]));
        DB::table(self::TABLE)->insert($this->row(['contact_name' => 'Someone Else', 'is_emergency' => 1]));
        // Another patient of the same clinic may share every value and have its own primary.
        $sibling = Patient::query()->where('clinic_id', $this->patient()->clinic_id)->where('id', '<>', $this->patient()->id)->firstOrFail();
        DB::table(self::TABLE)->insert($this->row(['patient_id' => $sibling->id, 'is_primary' => 1]));

        // A removed row never blocks, and restoring it must not recreate a conflict.
        DB::table(self::TABLE)->where('id', $id)->update(['is_primary' => 0, 'deleted_at' => now()]);
        DB::table(self::TABLE)->insert($this->row(['is_primary' => 1]));
        $this->reject(fn () => DB::table(self::TABLE)->where('id', $id)->update(['deleted_at' => null]));
        $this->assertDatabaseCount(self::TABLE, 6);
    }

    public function test_rows_keep_their_owner_and_cannot_be_erased(): void
    {
        $id = DB::table(self::TABLE)->insertGetId($this->row());
        $record = DB::table(self::TABLE)->where('id', $id);
        $sibling = Patient::query()->where('clinic_id', $this->patient()->clinic_id)->where('id', '<>', $this->patient()->id)->firstOrFail();

        $this->reject(fn () => $record->update(['patient_id' => $sibling->id]));
        $this->reject(fn () => $record->update(['clinic_id' => 999999]));
        $this->reject(fn () => $record->delete());
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_deceased_patients_are_read_only(): void
    {
        $patient = $this->patient();
        $id = DB::table(self::TABLE)->insertGetId($this->row());
        // Built while this patient is still the first active one.
        $another = $this->row(['contact_name' => 'Another', 'phone_e164' => '+15550000009']);
        DB::table('patients')->where('id', $patient->id)->update(['status' => 'deceased']);

        $this->reject(fn () => DB::table(self::TABLE)->insert($another));
        $this->reject(fn () => DB::table(self::TABLE)->where('id', $id)->update(['contact_name' => 'Renamed']));
        $this->reject(fn () => DB::table(self::TABLE)->where('id', $id)->update(['deleted_at' => now()]));
        $this->assertDatabaseHas(self::TABLE, ['id' => $id, 'deleted_at' => null]);
    }

    public function test_model_factory_casts_hidden_values_and_soft_delete(): void
    {
        $contact = PatientContact::factory()->forPatient($this->patient())->create()->refresh();

        $this->assertSame(PatientContactType::Relative, $contact->contact_type);
        $this->assertSame(PatientContactRelationship::OtherRelative, $contact->relationship);
        $this->assertFalse($contact->is_emergency);
        $this->assertFalse($contact->is_primary);
        foreach (['contact_name', 'phone_e164', 'email'] as $personal) {
            $this->assertArrayNotHasKey($personal, $contact->toArray());
        }
        $this->assertTrue($contact->patient->is($this->patient()));
        $this->assertFalse($contact->isFillable('clinic_id'));

        $contact->delete();
        $this->assertSoftDeleted($contact);
    }

    private function patient(): Patient
    {
        return Patient::query()->where('status', 'active')->orderBy('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function row(array $overrides = []): array
    {
        $patient = $this->patient();

        return array_replace([
            'clinic_id' => $patient->clinic_id, 'patient_id' => $patient->id,
            'contact_name' => 'Synthetic Contact A', 'relationship' => 'other_relative', 'contact_type' => 'relative',
            'phone_e164' => '+15550000001', 'email' => null,
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides);
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted a forbidden write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
