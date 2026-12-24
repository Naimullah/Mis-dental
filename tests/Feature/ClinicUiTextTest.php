<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Clinics\ClinicUiText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class ClinicUiTextTest extends TestCase
{
    use BuildsClinicUiAdmin;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->clinicUiAdmin());
        $this->ensureClinic(51);
    }

    public function test_only_an_approved_override_of_the_same_clinic_and_language_applies(): void
    {
        $this->override('pending');
        $this->assertSame('Welcome to Noor', $this->text(50, 'en'));

        DB::table('clinic_ui_translation_overrides')->update(['review_status' => 'rejected', 'reviewed_by_user_id' => User::factory()->create()->id]);
        $this->assertSame('Welcome to Noor', $this->text(50, 'en'));

        DB::table('clinic_ui_translation_overrides')->update(['review_status' => 'approved']);
        $this->assertSame('Hello from Noor', $this->text(50, 'en'));
        $this->assertSame('Welcome to Noor', $this->text(51, 'en'));
        app()->setLocale('en');
        $this->assertSame('Hello from Noor', app(ClinicUiText::class)->get(Clinic::findOrFail(50), 'clinic.welcome', ['clinic' => 'Noor']));
    }

    public function test_falls_back_to_system_text_then_english(): void
    {
        trans()->addLines(['*.Welcome to :clinic' => 'System :clinic'], 'fa-AF');

        $this->assertSame('System Noor', $this->text(50, 'fa-AF'));
        $this->assertSame('Welcome to Noor', $this->text(50, 'zz'));
    }

    public function test_override_is_ignored_while_its_language_is_disabled(): void
    {
        $this->override('approved');
        DB::table('clinic_supported_locales')->where(['clinic_id' => 50, 'locale_code' => 'en'])
            ->update(['is_default' => false, 'is_enabled' => false]);

        $this->assertSame('Welcome to Noor', $this->text(50, 'en'));
    }

    public function test_unknown_keys_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ClinicUiText::class)->get(Clinic::findOrFail(50), 'clinic.unknown');
    }

    private function override(string $status): void
    {
        DB::table('clinic_ui_translation_overrides')->insert([
            'clinic_id' => 50, 'locale_code' => 'en', 'translation_key' => 'clinic.welcome',
            'message_text' => 'Hello from :clinic', 'review_status' => $status,
            'reviewed_by_user_id' => $status === 'pending' ? null : User::factory()->create()->id,
        ]);
    }

    private function text(int $clinicId, string $locale): string
    {
        return app(ClinicUiText::class)->get(Clinic::findOrFail($clinicId), 'clinic.welcome', ['clinic' => 'Noor'], $locale);
    }
}
