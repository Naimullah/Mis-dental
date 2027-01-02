<?php

namespace Tests\Feature;

use App\Enums\ClinicLegalEntityStatus;
use App\Models\LegalEntities\ClinicLegalEntity;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicLegalEntitySchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
    }

    public function test_factory_makes_a_draft_and_finished_rows_with_an_encrypted_identifier(): void
    {
        $draft = ClinicLegalEntity::factory()->forClinic(50)->create();
        $registered = ClinicLegalEntity::factory()->forClinic(50)->registered()->withTaxIdentifier('SYNTHETIC-TAX-1')->create();
        $retired = ClinicLegalEntity::factory()->forClinic(51)->retired()->create();

        $this->assertSame(ClinicLegalEntityStatus::Draft, $draft->fresh()->registration_status);
        $this->assertNull($draft->fresh()->registration_number);
        $this->assertSame(ClinicLegalEntityStatus::Registered, $registered->fresh()->registration_status);
        $this->assertSame('2020-01-01', $registered->fresh()->registered_at?->toDateString());
        $this->assertSame(ClinicLegalEntityStatus::Retired, $retired->fresh()->registration_status);
        $this->assertSame(50, $registered->clinic->id);
        $this->assertSame(0, $registered->taxRegistrations()->count());

        $raw = (string) $registered->getRawOriginal('tax_identifier_encrypted');
        $this->assertNotSame('SYNTHETIC-TAX-1', $raw);
        $this->assertSame('SYNTHETIC-TAX-1', Crypt::decryptString($raw));
        $this->assertArrayNotHasKey('tax_identifier_encrypted', $registered->toArray());
        $this->assertNotContains('tax_identifier_encrypted', (new ClinicLegalEntity)->getFillable());
    }

    public function test_the_indexes_parents_and_checks_hold_for_factory_rows(): void
    {
        $indexed = DB::table('sqlite_schema')->where('tbl_name', 'clinic_legal_entities')->where('type', 'index')->pluck('name')->all();
        $this->assertContains('clinic_legal_entities_clinic_status_idx', $indexed);
        $this->assertContains('clinic_legal_entities_country_idx', $indexed);
        $this->assertContains('clinic_legal_entities_clinic_identity_idx', $indexed);

        foreach ([
            fn () => ClinicLegalEntity::factory()->forClinic(9999)->create(),
            fn () => ClinicLegalEntity::factory()->forClinic(50)->state(['country_code' => 'ZZ'])->create(),
            fn () => ClinicLegalEntity::factory()->forClinic(50)->state(['legal_name' => '   '])->create(),
            fn () => ClinicLegalEntity::factory()->forClinic(50)->state(['legal_name' => str_repeat('x', 201)])->create(),
            fn () => ClinicLegalEntity::factory()->forClinic(50)->registered()->state(['registered_at' => null])->create(),
            fn () => ClinicLegalEntity::factory()->forClinic(50)->registered()->state(['registration_number' => null])->create(),
            fn () => DB::table('clinic_legal_entities')->insert([
                'clinic_id' => 50, 'country_code' => 'AF', 'legal_name' => 'Bad status', 'registration_status' => 'closed',
                'created_at' => now(), 'updated_at' => now(),
            ]),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertSame(0, ClinicLegalEntity::query()->count());
            }
        }
    }

    public function test_finished_rows_keep_their_history_even_when_made_by_the_factory(): void
    {
        $registered = ClinicLegalEntity::factory()->forClinic(50)->registered()->create();
        $retired = ClinicLegalEntity::factory()->forClinic(50)->retired()->create();

        foreach ([
            fn () => $registered->forceFill(['legal_name' => 'Changed'])->save(),
            fn () => $retired->forceFill(['registration_status' => 'registered'])->save(),
            fn () => $registered->forceFill(['clinic_id' => 51])->save(),
            fn () => $registered->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertSame(2, ClinicLegalEntity::query()->count());
            }
        }
        $this->assertNotSame('Changed', $registered->fresh()->legal_name);
    }
}
