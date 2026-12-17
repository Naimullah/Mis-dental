<?php

namespace Tests\Feature;

use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicLegalEntityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-legal-entities';

    private const DETAILS = [
        'country_code' => 'AF', 'legal_name' => 'Example Dental Ltd',
        'registration_number' => '000456', 'registered_at' => '2026-05-04',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
    }

    public function test_protected_lifecycle_encrypts_and_never_returns_tax_identifiers(): void
    {
        $path = self::URL.'/50';
        $secret = 'TAX-123456';
        $this->post($path, self::DETAILS)->assertRedirect(route('login'));
        $owner = User::factory()->create();
        $this->actingAs($owner)->post($path, self::DETAILS)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->from(self::URL);

        $this->post($path, [...self::DETAILS, 'legal_name' => '', 'tax_identifier' => $secret])
            ->assertSessionHasErrors('legal_name')->assertSessionMissing('_old_input.tax_identifier');
        $this->post($path, [...self::DETAILS, 'registered_at' => null, 'tax_identifier' => $secret])
            ->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $entity = ClinicLegalEntity::sole();
        $ciphertext = $entity->getRawOriginal('tax_identifier_encrypted');
        $this->assertNotSame($secret, $ciphertext);
        $this->assertSame($secret, Crypt::decryptString($ciphertext));
        $this->assertArrayNotHasKey('tax_identifier_encrypted', $entity->toArray());
        $item = $path.'/'.$entity->id;

        $this->putJson(self::URL.'/51/'.$entity->id, self::DETAILS)->assertNotFound();
        $this->patchJson($item.'/register')->assertUnprocessable()->assertJsonValidationErrors('registration_status');
        $this->put($item, self::DETAILS)->assertSessionHasNoErrors();
        $this->assertSame($ciphertext, $entity->fresh()->getRawOriginal('tax_identifier_encrypted'));
        $this->patch($item.'/register')->assertSessionHasNoErrors();
        $this->putJson($item, [...self::DETAILS, 'legal_name' => 'Changed'])
            ->assertUnprocessable()->assertJsonValidationErrors('registration_status');
        $this->patch($item.'/retire')->assertSessionHasNoErrors();
        $this->patch($item.'/retire')->assertSessionHasNoErrors();

        $this->get(self::URL.'?q=000456&clinic=50&country=AF&status=retired')
            ->assertInertia(fn (Assert $page) => $page->component('platform/tenants/clinic-legal-entities/index')
                ->has('entities.data', 1)->where('entities.data.0.registered_at', '2026-05-04')
                ->where('entities.data.0.legal_name', self::DETAILS['legal_name'])
                ->missing('entities.data.0.tax_identifier_encrypted')
                ->missing('entities.data.0.tax_identifier'))
            ->assertDontSee($secret)->assertDontSee($ciphertext);
        $this->get(self::URL.'?q='.$secret)->assertInertia(fn (Assert $page) => $page->has('entities.data', 0));
        foreach (['created', 'updated', 'registered', 'retired'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')->where([
                'action' => 'clinic.legal_entity_'.$action, 'actor_id' => $owner->id, 'clinic_id' => 50,
                'entity_id' => (string) $entity->id,
            ])->count());
        }
        $this->assertStringNotContainsString($secret, DB::table('audit_logs')->get()->toJson());
    }

    public function test_database_preserves_registered_history_and_valid_parents(): void
    {
        $base = ['clinic_id' => 50, ...self::DETAILS, 'created_at' => now(), 'updated_at' => now()];
        $table = DB::table('clinic_legal_entities');
        $id = $table->insertGetId($base);
        $row = DB::table('clinic_legal_entities')->where('id', $id);
        $row->update(['registration_status' => 'registered']);

        foreach ([
            fn () => $table->insert([...$base, 'clinic_id' => 9999]),
            fn () => $table->insert([...$base, 'country_code' => 'ZZ']),
            fn () => $table->insert([...$base, 'registration_status' => 'registered', 'registered_at' => null]),
            fn () => $row->update(['legal_name' => 'Changed']),
            fn () => $row->update(['tax_identifier_encrypted' => 'replaced']),
            fn () => $row->update(['clinic_id' => 51]),
            fn () => $row->update(['registration_status' => 'draft']),
            fn () => $row->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseHas('clinic_legal_entities', ['id' => $id, 'registration_status' => 'registered']);
            }
        }
    }
}
