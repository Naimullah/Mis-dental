<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicTranslation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 28: audit values, one row per clinic and language, restore, fallback edges, tenant isolation and access. */
class ClinicTranslationAuditTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        Clinic::findOrFail(50)->update(['default_locale_code' => 'fa-AF']);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
    }

    public function test_every_event_records_before_and_after_values_and_is_signed(): void
    {
        $dari = self::URL.'/50/translations/fa-AF';

        $this->put($dari, ['display_name' => 'نام یک', 'public_description' => 'توضیح'])->assertSessionHasNoErrors();
        $this->assertEquals(['display_name' => [null, 'نام یک'], 'public_description' => [null, 'توضیح']], $this->changes('created'));

        $this->put($dari, ['display_name' => 'نام دو', 'public_description' => 'توضیح'])->assertSessionHasNoErrors();
        $this->assertEquals(['display_name' => ['نام یک', 'نام دو']], $this->changes('updated'));

        $this->put($dari, ['display_name' => 'نام دو'])->assertSessionHasNoErrors();
        $this->assertEquals(['public_description' => ['توضیح', null]], $this->changes('updated', 1));

        $this->put($dari, ['display_name' => 'نام دو'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->events('updated')->count(), 'Saving the same texts again writes nothing.');

        $this->delete($dari)->assertSessionHasNoErrors();
        $this->assertEquals(['display_name' => ['نام دو', null]], $this->changes('removed'));
        $this->delete($dari)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->events('removed')->count(), 'Removing twice records one event.');

        $audit = app(AuditTrail::class);
        foreach (AuditLog::query()->where('entity_type', 'clinic_translation')->get() as $event) {
            $this->assertTrue($audit->verify($event));
            $this->assertSame('50:fa-AF', $event->entity_id);
            $this->assertSame($this->owner->id, (int) $event->actor_id);
        }
        foreach (DB::table('audit_log_changes')->get() as $row) {
            $this->assertTrue($audit->verifyChange([
                'audit_log_id' => $row->audit_log_id, 'field' => $row->field, 'old_value' => $row->old_value,
                'new_value' => $row->new_value, 'integrity_hash' => $row->integrity_hash,
            ]));
        }
    }

    public function test_a_failed_audit_detail_undoes_the_write(): void
    {
        DB::unprepared("CREATE TRIGGER fixture_refuse_translation_detail BEFORE INSERT ON audit_log_changes WHEN NEW.field = 'display_name' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->putJson(self::URL.'/50/translations/fa-AF', ['display_name' => 'نام'])->assertServerError();
        } finally {
            DB::unprepared('DROP TRIGGER fixture_refuse_translation_detail');
        }

        $this->assertSame(0, DB::table('clinic_translations')->count());
        $this->assertSame(0, $this->events('created')->count());
    }

    public function test_a_language_has_one_row_and_a_removed_language_comes_back_on_the_same_row(): void
    {
        $dari = self::URL.'/50/translations/fa-AF';
        $this->put($dari, ['display_name' => 'یک'])->assertSessionHasNoErrors();
        $this->put($dari, ['display_name' => 'دو'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('clinic_translations')->where('clinic_id', 50)->count());

        $this->delete($dari)->assertSessionHasNoErrors();
        $this->assertSame(0, ClinicTranslation::query()->count());
        $this->assertSame(1, DB::table('clinic_translations')->whereNotNull('deleted_at')->count());

        $this->put($dari, ['display_name' => 'سه'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('clinic_translations')->count());
        $this->assertSame(0, DB::table('clinic_translations')->whereNotNull('deleted_at')->count());
        $this->assertSame('سه', ClinicTranslation::query()->sole()->display_name);
        $this->assertSame(1, $this->events('created')->count());
        $this->assertSame(1, $this->events('restored')->count());
        $changes = $this->changes('restored');
        $this->assertSame(['دو', 'سه'], $changes['display_name']);
        $this->assertNotNull($changes['deleted_at'][0]);
        $this->assertNull($changes['deleted_at'][1]);
    }

    public function test_the_fallback_skips_removed_rows_and_disabled_languages(): void
    {
        ClinicTranslation::factory()->forClinic(50, 'fa-AF')->create(['display_name' => 'Default row']);
        ClinicTranslation::factory()->forClinic(50, 'ps-AF')->create(['display_name' => 'Interface row']);
        $this->withSession(['locale' => 'ps-AF']);

        $seen = [$this->localizedName()];

        DB::table('clinic_translations')->where(['clinic_id' => 50, 'locale_code' => 'ps-AF'])->update(['deleted_at' => now()]);
        $seen[] = $this->localizedName();

        DB::table('locales')->where('code', 'fa-AF')->update(['is_active' => false]);
        $seen[] = $this->localizedName();

        DB::table('locales')->where('code', 'fa-AF')->update(['is_active' => true]);
        DB::table('clinic_translations')->where(['clinic_id' => 50, 'locale_code' => 'fa-AF'])->update(['deleted_at' => now()]);
        $seen[] = $this->localizedName();

        $this->assertSame(['Interface row', 'Default row', 'Test clinic 50', 'Test clinic 50'], $seen);
    }

    public function test_one_clinic_never_reads_or_changes_another_clinics_translations(): void
    {
        ClinicTranslation::factory()->forClinic(51, 'fa-AF')->create(['display_name' => 'Other clinic name']);

        $this->put(self::URL.'/50/translations/fa-AF', ['display_name' => 'Mine'])->assertSessionHasNoErrors();
        $this->delete(self::URL.'/50/translations/ps-AF')->assertSessionHasNoErrors();

        $this->assertSame('Other clinic name', DB::table('clinic_translations')->where('clinic_id', 51)->value('display_name'));
        $this->assertSame(0, DB::table('audit_logs')->where('entity_id', 'like', '51:%')->count());
        $this->putJson(self::URL.'/999/translations/fa-AF', ['display_name' => 'Nobody'])->assertNotFound();
        $this->get(self::URL.'?q=TEST-51')->assertInertia(fn (Assert $page) => $page
            ->where('clinics.data.0.localized_name', 'Test clinic 51'));
    }

    public function test_clinic_scope_and_unprivileged_users_are_turned_away_and_a_closed_clinic_refuses_changes(): void
    {
        ClinicTranslation::factory()->forClinic(50, 'fa-AF')->create(['display_name' => 'Keep']);

        foreach ([User::factory()->create(['scope' => 'clinic']), User::factory()->create(['scope' => 'platform'])] as $outsider) {
            $this->actingAs($outsider);
            $this->putJson(self::URL.'/50/translations/fa-AF', ['display_name' => 'Changed'])->assertForbidden();
            $this->deleteJson(self::URL.'/50/translations/fa-AF')->assertForbidden();
        }
        $this->assertSame('Keep', DB::table('clinic_translations')->value('display_name'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'clinic.translation_%')->count());

        $this->actingAs($this->owner);
        app(ClinicService::class)->close($this->owner, 50);
        $this->putJson(self::URL.'/50/translations/fa-AF', ['display_name' => 'Late'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->deleteJson(self::URL.'/50/translations/fa-AF')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('Keep', DB::table('clinic_translations')->value('display_name'));
    }

    public function test_bad_input_is_refused(): void
    {
        $dari = self::URL.'/50/translations/fa-AF';
        foreach ([
            ['display_name' => ''],
            ['display_name' => '   '],
            ['display_name' => str_repeat('n', 161)],
            ['display_name' => 'Fine', 'public_description' => str_repeat('x', 4001)],
            ['display_name' => "Bad\u{202E}name"],
            ['display_name' => 'Fine', 'clinic_id' => 51],
            ['display_name' => 'Fine', 'locale_code' => 'ps-AF'],
        ] as $payload) {
            $this->putJson($dari, $payload)->assertUnprocessable();
        }
        $this->putJson(self::URL.'/50/translations/xx', ['display_name' => 'Fine'])->assertNotFound();
        $this->assertSame(0, DB::table('clinic_translations')->count());
    }

    private function localizedName(): string
    {
        return (string) $this->get(self::URL.'?q=TEST-50')->inertiaProps('clinics.data.0.localized_name');
    }

    /** @return Collection<int, \stdClass> */
    private function events(string $action): Collection
    {
        return DB::table('audit_logs')->where('action', 'clinic.translation_'.$action)->orderBy('occurred_at')->orderBy('id')->get();
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    private function changes(string $action, int $index = 0): array
    {
        $event = $this->events($action)[$index];

        return DB::table('audit_log_changes')->where('audit_log_id', $event->id)->get()
            ->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all();
    }
}
