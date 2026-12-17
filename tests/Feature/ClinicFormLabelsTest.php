<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Clinic translation and settings forms word rejections and field names in the interface language. */
class ClinicFormLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_messages_are_translated_and_name_the_field(): void
    {
        $this->withoutVite();
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->ensureClinic(50);

        foreach (['fa-AF', 'ps-AF'] as $locale) {
            $this->actingAs($owner)->withSession(['locale' => $locale]);
            $this->put('/platform/tenants/clinics/50/translations/fa-AF', ['display_name' => str_repeat('x', 200)])
                ->assertSessionHasErrors('display_name');
            $this->assertWorded('display_name', 'Display name', $locale);
            $this->put('/platform/tenants/clinic-settings/50', ['appointment_buffer_minutes' => 121])
                ->assertSessionHasErrors('appointment_buffer_minutes');
            $this->assertWorded('appointment_buffer_minutes', 'Appointment buffer (minutes)', $locale);
        }
    }

    private function assertWorded(string $field, string $label, string $locale): void
    {
        $message = session('errors')->first($field);
        $this->assertStringContainsString(mb_strtolower(__($label, [], $locale)), $message);
        $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bmust\b/', $message);
    }
}
