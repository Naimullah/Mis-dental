<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicContactTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-contacts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
    }

    public function test_contacts_are_normalized_and_primary_replacement_is_atomic(): void
    {
        $owner = User::factory()->create();
        $base = self::URL.'/50';
        $phone = ['contact_type' => 'phone', 'contact_value' => '+93 (70) 123-4567'];
        $this->post($base, $phone)->assertRedirect(route('login'));
        $this->actingAs($owner)->post($base, $phone)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->from(self::URL);

        $this->post($base, [...$phone, 'is_primary' => true])->assertSessionHasNoErrors();
        $first = DB::table('clinic_contacts')->where('clinic_id', 50)->sole();
        $this->assertSame('+93701234567', $first->normalized_value);
        $this->assertSame($phone['contact_value'], $first->contact_value);
        $this->assertFalse((bool) $first->is_public);
        $this->post($base, [...$phone, 'contact_value' => '+93 70 234 5678', 'is_primary' => true, 'is_public' => true])->assertSessionHasNoErrors();
        $second = DB::table('clinic_contacts')->where('normalized_value', '+93702345678')->sole();
        $this->postJson($base, [...$phone, 'contact_value' => '+93701234567', 'is_primary' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('contact_value');
        $this->assertDatabaseHas('clinic_contacts', ['id' => $second->id, 'is_primary' => true, 'is_public' => true]);
        $this->assertDatabaseHas('clinic_contacts', ['id' => $first->id, 'is_primary' => false]);

        $this->putJson(self::URL.'/51/'.$first->id, $phone)->assertNotFound();
        $this->deleteJson(self::URL.'/51/'.$first->id)->assertNotFound();
        $this->post(self::URL.'/51', $phone)->assertSessionHasNoErrors();
        $this->put($base.'/'.$first->id, [...$phone, 'contact_value' => '+93 70 000 0000'])->assertSessionHasNoErrors();
        $this->delete($base.'/'.$first->id)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('clinic_contacts', ['id' => $first->id, 'deleted_at' => null]);

        $this->get(self::URL.'?q=93702345678&visibility=public&type=phone&clinic=50')
            ->assertInertia(fn (Assert $page) => $page->component('platform/tenants/clinic-contacts/index')
                ->has('contacts.data', 1)->where('contacts.data.0.id', $second->id));
        foreach (['created' => 2, 'updated' => 1, 'primary_changed' => 3, 'visibility_changed' => 1, 'removed' => 1] as $action => $count) {
            $this->assertSame($count, DB::table('audit_logs')->where([
                'action' => 'clinic.contact_'.$action, 'clinic_id' => 50, 'actor_id' => $owner->id,
            ])->count());
        }
    }

    public function test_email_and_website_normalization_preserve_the_case_sensitive_parts(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner)->from(self::URL);
        $base = self::URL.'/50';
        foreach ([
            ['email', 'Info@EXAMPLE.ORG', 'Info@example.org'],
            ['email', 'info@EXAMPLE.ORG', 'info@example.org'],
            ['website', 'HTTPS://EXAMPLE.ORG/Booking?Ref=ABC', 'https://example.org/Booking?Ref=ABC'],
        ] as [$type, $value, $normalized]) {
            $this->post($base, ['contact_type' => $type, 'contact_value' => $value])->assertSessionHasNoErrors();
            $this->assertDatabaseHas('clinic_contacts', ['contact_value' => $value, 'normalized_value' => $normalized]);
        }
        foreach ([['phone', '070 123 4567'], ['email', 'invalid'], ['website', 'https://user@example.org'], ['website', 'ftp://example.org']] as [$type, $value]) {
            $this->postJson($base, ['contact_type' => $type, 'contact_value' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('contact_value');
        }
        $this->postJson($base, ['contact_type' => 'email', 'contact_value' => 'info@example.org', 'normalized_value' => 'bypass'])
            ->assertUnprocessable()->assertJsonValidationErrors('normalized_value');
        $this->assertDatabaseCount('clinic_contacts', 3);
    }

    public function test_database_constraints_enforce_ownership_uniqueness_and_primary_per_type(): void
    {
        $base = ['clinic_id' => 50, 'contact_type' => 'phone', 'contact_value' => '+93701234567',
            'normalized_value' => '+93701234567', 'is_primary' => true, 'created_at' => now()];
        $table = DB::table('clinic_contacts');
        $table->insert($base);
        foreach ([
            [...$base, 'clinic_id' => 99999],
            [...$base, 'is_primary' => false],
            [...$base, 'normalized_value' => '+93701234568'],
            [...$base, 'contact_type' => 'fax'],
        ] as $row) {
            try {
                DB::transaction(fn () => $table->insert($row));
                $this->fail('Expected the database to reject the contact.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_contacts', 1);
            }
        }
    }
}
