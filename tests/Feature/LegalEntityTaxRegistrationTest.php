<?php

namespace Tests\Feature;

use App\Models\LegalEntities\LegalEntityTaxRegistration;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LegalEntityTaxRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/legal-entity-tax-registrations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
    }

    public function test_tax_numbers_are_encrypted_and_registration_history_controls_retirement(): void
    {
        $id = $this->entity(50);
        $other = $this->entity(50);
        $draft = $this->entity(50, 'draft');
        $base = self::URL.'/50/'.$id;
        $secret = 'TAX-0123456789';
        $input = ['tax_type' => ' VAT ', 'valid_from' => '2020-01-01', 'tax_number' => $secret];
        $this->post($base, $input)->assertRedirect(route('login'));
        $owner = User::factory()->create();
        $this->actingAs($owner)->post($base, $input)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->from(self::URL);
        $this->post($base, [...$input, 'valid_from' => 'invalid'])->assertSessionHasErrors('valid_from')
            ->assertSessionMissing('_old_input.tax_number');
        $this->postJson(self::URL.'/51/'.$id, $input)->assertNotFound();
        $this->postJson(self::URL.'/50/'.$draft, $input)->assertUnprocessable()->assertJsonValidationErrors('legal_entity');
        $this->post($base, $input)->assertSessionHasNoErrors();

        $record = LegalEntityTaxRegistration::sole();
        $raw = $record->getRawOriginal('tax_number_encrypted');
        $this->assertNotSame($secret, $raw);
        $this->assertSame($secret, Crypt::decryptString($raw));
        $this->assertArrayNotHasKey('tax_number_encrypted', $record->toArray());
        $this->postJson($base, [...$input, 'valid_from' => '2100-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('valid_from');
        $this->get(self::URL.'?q=VAT&status=effective')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/legal-entity-tax-registrations/index')->has('registrations.data', 1)
            ->where('registrations.data.0.tax_type', 'vat')->missing('registrations.data.0.tax_number_encrypted'))
            ->assertDontSee($raw)->assertDontSee($secret);
        $this->get(self::URL.'?q='.$secret)->assertInertia(fn (Assert $page) => $page->has('registrations.data', 0));

        $retire = '/platform/tenants/clinic-legal-entities/50/'.$id.'/retire';
        $close = $base.'/'.$record->id.'/close';
        $this->patchJson($retire)->assertUnprocessable()->assertJsonValidationErrors('registration_status');
        $this->patchJson(self::URL.'/50/'.$other.'/'.$record->id.'/close', ['valid_until' => '2020-12-31'])->assertNotFound();
        $this->patchJson($close, ['valid_until' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
        $this->patch($close, ['valid_until' => '2020-12-31'])->assertSessionHasNoErrors();
        $this->patch($close, ['valid_until' => '2020-12-31'])->assertSessionHasNoErrors();
        $this->patchJson($close, ['valid_until' => '2021-01-01'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
        $this->postJson($base, [...$input, 'valid_from' => '2020-12-31'])->assertUnprocessable()->assertJsonValidationErrors('valid_from');
        $this->post($base, [...$input, 'valid_from' => '2021-01-01', 'valid_until' => '2021-12-31'])->assertSessionHasNoErrors();
        $this->patch($retire)->assertSessionHasNoErrors();
        $this->postJson($base, [...$input, 'valid_from' => '2100-01-01'])->assertUnprocessable()->assertJsonValidationErrors('legal_entity');

        $this->assertSame(2, DB::table('audit_logs')->where('action', 'clinic.tax_registration_created')->where('clinic_id', 50)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clinic.tax_registration_closed')->where('clinic_id', 50)->count());
        $this->assertStringNotContainsString($secret, DB::table('audit_logs')->get()->toJson());
    }

    public function test_database_blocks_overlaps_cross_clinic_writes_and_rewriting_history(): void
    {
        $id = $this->entity(50);
        $table = DB::table('legal_entity_tax_registrations');
        $base = ['clinic_id' => 50, 'legal_entity_id' => $id, 'tax_type' => 'vat',
            'tax_number_encrypted' => Crypt::encryptString('001234'), 'valid_from' => '2100-01-01', 'valid_until' => '2100-12-31', 'created_at' => now()];
        $row = DB::table('legal_entity_tax_registrations')->where('id', $table->insertGetId($base));

        foreach ([
            fn () => $table->insert([...$base, 'clinic_id' => 51]),
            fn () => $table->insert([...$base, 'valid_from' => '2100-12-31', 'valid_until' => null]),
            fn () => $table->insert([...$base, 'tax_type' => 'other', 'valid_from' => '2100-02-30']),
            fn () => $row->update(['tax_type' => 'other']),
            fn () => $row->update(['valid_until' => null]),
            fn () => $row->delete(),
            fn () => DB::table('clinic_legal_entities')->where('id', $id)->update(['registration_status' => 'retired']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('legal_entity_tax_registrations', 1);
            }
        }
    }

    private function entity(int $clinic, string $status = 'registered'): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Example Legal Entity',
            'registration_number' => '001234', 'registered_at' => '2020-01-01',
            'registration_status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
