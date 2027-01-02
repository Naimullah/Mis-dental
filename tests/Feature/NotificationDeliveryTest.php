<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Notifications\NotificationDelivery;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Content\DemoNotificationDeliverySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class NotificationDeliveryTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_APPOINTMENTS,
        P::VIEW_NOTIFICATION_DELIVERIES, P::CREATE_NOTIFICATION_DELIVERIES, P::UPDATE_NOTIFICATION_DELIVERIES];
    private const DATA = ['appointment_no' => 'AP-005101', 'channel' => 'email', 'event_code' => 'appointment_reminder',
        'request_key' => '5ac44cd8-a732-45c8-8cf5-46737347bdd1'];

    private array $f;
    private User $actor;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['notification-deliveries.simulate' => true, 'notification-deliveries.fingerprint_key' => bin2hex(random_bytes(32))]);
        $this->f = $this->fixture(51, true);
        $this->activate(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->appointment($this->f);
        $this->actor = $this->staff($this->f);
        $this->actingAs($this->actor);
        $this->url = "/clinics/51/branches/{$this->f['branch']}/notification-deliveries";
        NotificationTemplate::factory()->create(['clinic_id' => 51, 'is_active' => true]);
        DB::table('patient_communication_methods')->insert([
            'clinic_id' => 51, 'patient_id' => $this->f['patient'], 'method_type' => 'email', 'is_primary' => true,
            'value' => 'fixture@example.com', 'normalized_value' => 'fixture@example.com', 'verified_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function activate(int $clinic): void
    {
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Demo entity',
            'registration_number' => 'DEMO-'.$clinic, 'registration_status' => 'registered', 'registered_at' => '2026-01-01',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        DB::table('clinic_branches')->where('clinic_id', $clinic)->update(['legal_entity_id' => $entity, 'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN', 'default_locale_code' => DB::table('locales')->value('code'), 'status' => 'active']);
    }

    private function queue(array $data = []): string
    {
        $id = $this->postJson($this->url, $data + self::DATA)->assertCreated()->json('id');

        return $this->url.'/'.$id;
    }

    public function test_create_accept_confirm_audit_and_exact_replays(): void
    {
        $url = $this->queue();
        $this->assertSame($url, $this->queue());
        $this->patchJson($url.'/simulate-confirm')->assertUnprocessable();
        $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-005101'])->assertOk();
        $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-005101'])->assertOk();
        $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-009999'])->assertUnprocessable();
        $this->patchJson($url.'/cancel')->assertUnprocessable();
        $this->patchJson($url.'/simulate-confirm')->assertOk();
        $this->patchJson($url.'/simulate-confirm')->assertOk();
        $this->assertSame($url, $this->queue());
        $row = DB::table('notification_deliveries')->sole();
        $this->assertSame('delivered', $row->status);
        $this->assertNotNull($row->delivered_at);
        $this->assertSame('en', $row->locale_code_snapshot);
        $this->assertSame(64, strlen($row->rendered_content_hash));
        $this->assertSame(40, strlen($row->provider_ref));
        $this->assertSame('***@***', $row->recipient_masked);
        $logs = AuditLog::where('entity_type', 'notification_delivery')->orderBy('id')->get();
        $this->assertSame(['notification_delivery.queued','notification_delivery.sent','notification_delivery.delivered'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($this->actor->id, $log->actor_id);
            $this->assertSame(51, $log->clinic_id);
        }
        $json = $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.status', 'delivered');
        foreach (['fixture@example.com', 'Demo appointment', $row->provider_ref, $row->rendered_content_hash, 'patient_id', 'body_template'] as $private) {
            $json->assertDontSee($private);
            $this->assertStringNotContainsString($private, json_encode(DB::table('audit_log_changes')->get()));
            $this->assertStringNotContainsString($private, NotificationDelivery::sole()->toJson());
        }
    }

    public function test_reuse_and_contact_content_or_configuration_changes_fail_closed(): void
    {
        $url = $this->queue();
        $this->appointment($this->f, 2);
        $this->postJson($this->url, ['appointment_no' => 'AP-005102'] + self::DATA)->assertUnprocessable();
        $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-005102'])->assertUnprocessable();
        $accept = fn () => $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-005101'])->assertUnprocessable();
        DB::table('notification_templates')->update(['is_active' => false]);
        $accept();
        DB::table('notification_templates')->update(['is_active' => true]);
        DB::table('patient_communication_methods')->update(['normalized_value' => 'other@example.com']);
        $accept();
        DB::table('patient_communication_methods')->update(['verified_at' => null]);
        $accept();
        config(['notification-deliveries.fingerprint_key' => null]);
        $accept();
        $this->assertDatabaseCount('notification_deliveries', 1);
        $this->assertDatabaseHas('notification_deliveries', ['status' => 'queued']);
    }

    public function test_final_failures_cancellation_and_simulator_gate(): void
    {
        $url = $this->queue();
        $this->patchJson($url.'/simulate-fail', ['error_code' => 'private text'])->assertUnprocessable();
        config(['notification-deliveries.simulate' => false]);
        $this->patchJson($url.'/simulate-fail', ['error_code' => 'timeout'])->assertForbidden();
        $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-005101'])->assertForbidden();
        $this->patchJson($url.'/cancel')->assertOk();
        $this->patchJson($url.'/cancel')->assertOk();
        config(['notification-deliveries.simulate' => true]);
        $this->patchJson($url.'/simulate-fail', ['error_code' => 'timeout'])->assertUnprocessable();
        foreach ([false,true] as $sent) {
            $next = $this->queue(['request_key' => (string) Str::uuid()]);
            if ($sent) {
                $this->patchJson($next.'/simulate-accept', ['appointment_no' => 'AP-005101'])->assertOk();
            }
            $this->patchJson($next.'/simulate-fail', ['error_code' => 'timeout'])->assertOk();
            $this->patchJson($next.'/simulate-fail', ['error_code' => 'timeout'])->assertOk();
            $this->patchJson($next.'/simulate-fail', ['error_code' => 'rejected'])->assertUnprocessable();
            $this->patchJson($next.'/simulate-confirm')->assertUnprocessable();
        }
        $this->assertSame(2, DB::table('notification_deliveries')->where('status','failed')->count());
    }

    public function test_tenant_branch_and_permission_isolation(): void
    {
        $url = $this->queue();
        $foreign = $this->fixture(52, true);
        $this->activate(52);
        $this->appointment($foreign);
        $this->postJson($this->url, ['appointment_no' => 'AP-005201'] + self::DATA)->assertUnprocessable();
        foreach (['patient_id','branch_id','clinic_id','template_id','recipient_masked','provider_ref','status'] as $field) {
            $this->postJson($this->url, self::DATA + [$field => 52])->assertUnprocessable();
        }
        $base = "/clinics/52/branches/{$foreign['branch']}/notification-deliveries";
        $this->getJson($base)->assertForbidden();
        $this->actingAs($this->staff($foreign))->getJson($this->url)->assertForbidden();
        $this->patchJson($url.'/cancel')->assertForbidden();
        $this->getJson($base)->assertJsonPath('total', 0);
        $this->patchJson($base.'/1/cancel')->assertNotFound();
        $this->actingAs($this->staff($this->f, false, [P::VIEW_PATIENTS]))->getJson($this->url)->assertForbidden();
        $this->actingAs($this->staff($this->f, false, [P::VIEW_PATIENTS,P::VIEW_NOTIFICATION_DELIVERIES]))->getJson($this->url)->assertOk();
        $this->postJson($this->url, self::DATA)->assertForbidden();
        $this->patchJson($url.'/cancel')->assertForbidden();
        $this->assertDatabaseHas('notification_deliveries', ['status' => 'queued']);
    }

    public function test_composite_keys_snapshots_and_retention(): void
    {
        $this->queue();
        $fk = collect(DB::select('PRAGMA foreign_key_list(notification_deliveries)'));
        $this->assertSame('notification_templates', $fk->firstWhere('from', 'template_id')->table);
        $this->assertFalse($fk->contains('table', 'consent_templates'));
        $this->assertSame(3, $fk->where('from', 'clinic_id')->where('to', 'clinic_id')->count());
        $foreign = $this->fixture(52, true);
        $template = NotificationTemplate::factory()->create(['clinic_id' => 52, 'is_active' => true]);
        $table = DB::table('notification_deliveries');
        $data = (array) $table->first();
        unset($data['id']);
        $data['provider_ref'] = bin2hex(random_bytes(20));
        foreach (['branch_id' => $foreign['branch'], 'patient_id' => $foreign['patient'], 'template_id' => $template->id,
            'status' => 'sent', 'recipient_masked' => 'fixture@example.com', 'rendered_content_hash' => 'short'] as $key => $value) {
            $this->rejected(fn () => $table->insert([$key => $value] + $data));
        }
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO notification_deliveries SELECT * FROM notification_deliveries'));
        $this->rejected(fn () => $table->update(['status' => 'delivered', 'delivered_at' => now()]));
        $this->rejected(fn () => $table->update(['status' => 'sent', 'rendered_content_hash' => str_repeat('a',64)]));
        $this->rejected(fn () => DB::table('notification_templates')->where('clinic_id',51)->update(['subject' => 'New text']));
        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    public function test_audit_failure_rolls_back_both_actions(): void
    {
        $url = $this->queue();
        DB::statement("CREATE TRIGGER stop_delivery BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
        $this->patchJson($url.'/cancel')->assertStatus(500);
        $this->postJson($this->url, ['request_key' => (string) Str::uuid()] + self::DATA)->assertStatus(500);
        $this->assertDatabaseCount('notification_deliveries', 1);
        $this->assertDatabaseHas('notification_deliveries', ['status' => 'queued']);
    }

    public function test_same_clinic_branch_restrictions_and_revoked_contact_access(): void
    {
        $url = $this->queue();
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'name' => 'Second', 'code' => 'SECOND', 'status' => 'draft']);
        $other = "/clinics/51/branches/$branch/notification-deliveries";
        $this->getJson($other)->assertForbidden();
        $this->actingAs($this->staff(['branch' => $branch] + $this->f))->getJson($this->url)->assertForbidden();
        $this->patchJson($url.'/cancel')->assertForbidden();
        $this->actingAs($this->staff($this->f, false, array_diff(self::ALL, [P::VIEW_SENSITIVE_PATIENT_DATA])));
        $this->postJson($this->url, self::DATA)->assertForbidden();
        $this->patchJson($url.'/simulate-accept', ['appointment_no' => 'AP-005101'])->assertForbidden();
        $this->assertDatabaseHas('notification_deliveries', ['status' => 'queued']);
    }

    public function test_verified_phone_mask_and_explicit_locale_without_fallback(): void
    {
        DB::table('patient_communication_methods')->update(['method_type' => 'phone', 'normalized_value' => '+93700123456', 'value' => '+93700123456']);
        NotificationTemplate::sole()->update(['channel' => 'sms']);
        $this->queue(['channel' => 'sms']);
        $this->getJson($this->url)->assertJsonPath('data.0.recipient_masked', '***56')->assertDontSee('93700123456');
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'text_direction' => 'RTL', 'english_name' => 'Dari', 'is_active' => true]);
        DB::table('patients')->where('id', $this->f['patient'])->update(['preferred_locale_code' => 'fa-AF']);
        $this->postJson($this->url, ['channel' => 'sms', 'request_key' => (string) Str::uuid()] + self::DATA)->assertUnprocessable();
        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    public function test_demo_seed_listing_and_filters(): void
    {
        DB::table('clinics')->where('id',51)->update(['code' => 'DEMO-KABUL']);
        $template = NotificationTemplate::sole();
        $template->update(['subject' => 'Demo appointment at {{clinic_name}}']);
        $this->seed(DemoNotificationDeliverySeeder::class);
        $this->seed(DemoNotificationDeliverySeeder::class);
        $this->assertDatabaseCount('notification_deliveries', 1);
        NotificationDelivery::factory()->count(10)->create(['clinic_id' => 51, 'branch_id' => $this->f['branch'],
            'patient_id' => $this->f['patient'], 'template_id' => $template->id]);
        $this->getJson($this->url.'?page=2')->assertJsonCount(1, 'data');
        $this->getJson($this->url.'?status=cancelled&channel=email&id=1')->assertJsonPath('total', 1);
        $this->getJson($this->url.'?sort=oldest')->assertJsonPath('data.0.id', 1);
        $this->get($this->url)->assertInertia(fn (Page $p) => $p->component('clinic/notification-deliveries/index')
            ->where('abilities.queue', true)->where('notificationDeliveriesUrl', $this->url));
    }
}
