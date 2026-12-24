<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Table 103, sheet step 6: a valid create succeeds and is audited; another clinic's rows are neither read nor changed.
 * Access is the flat platform-wide permission (owner's Step 2 decision), so the denied user is one without it.
 */
class ClinicSupportedLocaleAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    private function url(int $clinic): string
    {
        return "/platform/tenants/clinics/{$clinic}/supported-locales";
    }

    public function test_a_valid_create_succeeds_and_is_audited_by_the_signed_actor(): void
    {
        $this->actingAs($this->owner)->put($this->url(50).'/fa-AF', ['action' => 'enable'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false]);

        $log = AuditLog::where('action', 'clinic.locale_enabled')->sole();
        $this->assertSame($this->owner->id, (int) $log->actor_id);
        $this->assertSame('50:fa-AF', (string) $log->entity_id);
        $this->assertSame(50, $log->clinic_id);
        $this->assertTrue(app(AuditTrail::class)->verify($log), 'The audit entry is signed.');
    }

    public function test_another_clinics_rows_are_neither_read_nor_changed(): void
    {
        $this->actingAs($this->owner)->put($this->url(50).'/fa-AF', ['action' => 'enable'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('clinic_supported_locales', ['clinic_id' => 51, 'locale_code' => 'fa-AF']);

        // The other clinic's list does not show this clinic's membership.
        $this->get($this->url(51).'?state=enabled')->assertInertia(fn ($page) => $page
            ->has('clinicLocales.data', 1)->where('clinicLocales.data.0.code', 'en'));

        // A request for one clinic cannot name another.
        $this->put($this->url(50).'/fa-AF', ['action' => 'disable', 'clinic_id' => 51])->assertSessionHasErrors('clinic_id');
        $this->put($this->url(51).'/en', ['action' => 'disable'])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true]);
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 51, 'locale_code' => 'en', 'is_enabled' => true]);
    }

    public function test_a_user_without_the_permission_cannot_read_or_change(): void
    {
        $this->get($this->url(50))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());
        $this->get($this->url(50))->assertForbidden();
        $this->put($this->url(50).'/fa-AF', ['action' => 'enable'])->assertForbidden();
        $this->assertDatabaseCount('clinic_supported_locales', 2);
        $this->assertSame(0, AuditLog::where('entity_type', 'clinic_supported_locale')->count());
    }
}
