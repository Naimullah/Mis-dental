<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Services\Notifications\NotificationTemplates;
use App\Services\Notifications\NotificationText;
use Database\Seeders\Content\DemoNotificationTemplateSeeder;
use Illuminate\Validation\ValidationException;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class NotificationTemplateTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/notification-templates';
    private const DATA = [
        'event_code' => 'appointment_reminder', 'channel' => 'email', 'locale_code' => 'en',
        'subject' => 'Visit at {{clinic_name}}', 'body_template' => 'Date {{appointment_date}}', 'is_active' => false,
    ];

    private User $actor;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_NOTIFICATION_TEMPLATES, Permission::CREATE_NOTIFICATION_TEMPLATES,
            Permission::UPDATE_NOTIFICATION_TEMPLATES, Permission::ARCHIVE_NOTIFICATION_TEMPLATES, Permission::RESTORE_NOTIFICATION_TEMPLATES);
        $this->actingAs($this->actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    private function createTemplate(array $changes = []): string
    {
        $id = $this->postJson(self::URL, $changes + self::DATA)->assertCreated()->json('id');

        return self::URL.'/'.$id;
    }

    public function test_audited_lifecycle_and_inactive_restore(): void
    {
        $url = $this->createTemplate();
        $this->putJson($url, ['is_active' => true] + self::DATA)->assertOk();
        $this->deleteJson($url)->assertUnprocessable();
        $this->putJson($url, ['subject' => 'Private wording'] + self::DATA)->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->getJson(self::URL)->assertJsonPath('total', 0);
        $this->getJson(self::URL.'?status=archived')->assertJsonPath('total', 1);
        $this->putJson($url, self::DATA)->assertNotFound();
        $this->patchJson($url.'/restore')->assertOk();
        $this->assertFalse(NotificationTemplate::sole()->is_active);
        $this->patchJson($url.'/restore')->assertNotFound();
        $logs = AuditLog::where('entity_type', 'notification_template')->orderBy('id')->get();
        $this->assertSame(['notification_template.created','notification_template.updated','notification_template.updated',
            'notification_template.archived','notification_template.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(50, $log->clinic_id);
            $this->assertSame($this->actor->id, $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertDatabaseMissing('audit_log_changes', ['audit_log_id' => $log->id]);
        }
    }

    public function test_clinic_and_identity_isolation(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $foreign = NotificationTemplate::factory()->create(['clinic_id' => 51, 'subject' => 'Other clinic']);
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->component('clinic/notification-templates/index')
            ->where('initial.total', 0)->where('abilities.create', true));
        $this->get('/clinic/51/notification-templates')->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('errors/forbidden'));
        $this->postJson('/clinic/51/notification-templates', self::DATA)->assertForbidden();
        $this->postJson(self::URL, self::DATA + ['clinic_id' => 51])->assertUnprocessable();
        $url = self::URL.'/'.$foreign->id;
        $this->putJson($url, self::DATA)->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->createTemplate();
        $this->getJson(self::URL)->assertJsonPath('total', 1)->assertDontSee('Other clinic');
        $foreign->delete();
        $this->patchJson($url.'/restore')->assertNotFound();
        $this->getJson(self::URL.'?status=archived')->assertJsonPath('total', 0);
    }

    public function test_explicit_permissions_and_fresh_restore_authorization(): void
    {
        $url = $this->createTemplate();
        $this->deleteJson($url)->assertOk();
        foreach ([Permission::RESTORE_NOTIFICATION_TEMPLATES, Permission::CREATE_NOTIFICATION_TEMPLATES,
            Permission::UPDATE_NOTIFICATION_TEMPLATES, Permission::ARCHIVE_NOTIFICATION_TEMPLATES] as $permission) {
            $this->revoke($permission);
        }
        $this->getJson(self::URL)->assertOk();
        $this->patchJson($url.'/restore')->assertForbidden();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        $this->putJson($url, self::DATA)->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->revoke(Permission::VIEW_NOTIFICATION_TEMPLATES);
        $this->getJson(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->getJson(self::URL)->assertForbidden();
    }

    public function test_conflicts_protection_and_retained_deliveries(): void
    {
        $url = $this->createTemplate();
        $this->postJson(self::URL, self::DATA)->assertUnprocessable();
        $this->deleteJson($url)->assertOk();
        $next = $this->createTemplate();
        $this->patchJson($url.'/restore')->assertUnprocessable();
        config(['notification-templates.protected_events' => ['appointment_reminder']]);
        $this->deleteJson($next)->assertUnprocessable();
        config(['notification-templates.protected_events' => []]);
        $branch = \App\Models\Branches\ClinicBranch::where('clinic_id', 50)->sole();
        $patient = Patient::factory()->registeredAt($branch, $this->actor, 'PT-000001')->create();
        $template = NotificationTemplate::sole();
        $template->update(['is_active' => true]);
        \App\Models\Notifications\NotificationDelivery::factory()->create([
            'clinic_id' => 50, 'branch_id' => $branch->id, 'template_id' => $template->id, 'patient_id' => $patient->id,
        ]);
        $template->update(['is_active' => false]);
        $this->putJson($next, ['subject' => 'Changed'] + self::DATA)->assertUnprocessable();
        $this->deleteJson($next)->assertUnprocessable();
    }

    public function test_rejects_unsafe_templates_and_values(): void
    {
        foreach ([['subject' => "Hi\r\nBcc: other"], ['subject' => str_repeat('x', 161)], ['channel' => 'fax'],
            ['event_code' => 'unknown'], ['locale_code' => 'zz'], ['body_template' => '{{patient_name}}'],
            ['body_template' => '{{clinic_name}'], ['body_template' => '<script>'], ['body_template' => '{{php()}}'],
            ['body_template' => '  '], ['is_active' => 2]] as $changes) {
            $this->postJson(self::URL, $changes + self::DATA)->assertUnprocessable();
        }
        foreach (['', "Bad\nheader", '{{appointment_date}}', '<a>'] as $name) {
            try {
                NotificationText::render('{{clinic_name}}', 'subject', ['clinic_name' => $name]);
                $this->fail('Invalid substitution accepted');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('subject', $e->errors());
            }
        }
        $this->expectException(ValidationException::class);
        NotificationText::render('{{appointment_time}}', 'body_template', []);
    }

    public function test_preference_has_priority_and_only_absence_uses_default(): void
    {
        $clinic = Clinic::findOrFail(50);
        $patient = new Patient();
        $patient->clinic_id = 50;
        $this->createTemplate(['is_active' => true]);
        $resolve = fn () => app(NotificationTemplates::class)->forPatient($this->actor, $clinic, $patient,
            'appointment_reminder', 'email', ['appointment_date' => '2026-12-31', 'clinic_name' => 'Spoof']);
        $this->assertSame(['locale_code' => 'en', 'subject' => 'Visit at '.$clinic->name, 'body' => 'Date 2026-12-31'], $resolve());
        $patient->preferred_locale_code = 'fa-AF';
        $this->assertNull($resolve());
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'text_direction' => 'RTL', 'english_name' => 'Dari', 'is_active' => true]);
        $key = ['clinic_id' => 50, 'locale_code' => 'fa-AF'];
        DB::table('clinic_supported_locales')->insertOrIgnore($key + ['is_enabled' => true, 'is_default' => false]);
        $this->assertNull($resolve());
        $url = $this->createTemplate(['locale_code' => 'fa-AF', 'subject' => 'وقت ملاقات']);
        $this->assertNull($resolve());
        $this->putJson($url, ['locale_code' => 'fa-AF', 'subject' => 'وقت ملاقات', 'is_active' => true] + self::DATA)->assertOk();
        $this->assertSame('وقت ملاقات', $resolve()['subject']);
        DB::table('clinic_supported_locales')->where($key)->update(['is_enabled' => false]);
        $this->assertNull($resolve());
    }

    public function test_database_guards_and_audit_failure_rollback(): void
    {
        $url = $this->createTemplate();
        $row = DB::table('notification_templates');
        foreach ([fn () => $row->delete(), fn () => $row->update(['id' => 9]), fn () => $row->update(['clinic_id' => 88]),
            fn () => $row->update(['is_active' => 2]), fn () => $row->insert(self::DATA + ['clinic_id' => 50])] as $write) {
            try {
                $write();
                $this->fail('Invalid database write accepted');
            } catch (QueryException) {
                $this->assertDatabaseCount('notification_templates', 1);
            }
        }
        DB::statement("CREATE TRIGGER fail_log BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT,'test failure'); END");
        $this->putJson($url, ['subject' => 'Changed'] + self::DATA)->assertStatus(500);
        $this->deleteJson($url)->assertStatus(500);
        $this->postJson(self::URL, ['channel' => 'sms'] + self::DATA)->assertStatus(500);
        $this->assertSame(self::DATA['subject'], NotificationTemplate::sole()->subject);
    }

    public function test_wildcards_exclude_notification_permissions_and_non_admin_is_denied(): void
    {
        config(['role-permission-matrix' => ['clinic_admin' => ['clinic.notification_templates.*']]]);
        foreach ([Permission::VIEW_NOTIFICATION_TEMPLATES, Permission::RESTORE_NOTIFICATION_TEMPLATES,
            Permission::CREATE_NOTIFICATION_TEMPLATES, Permission::UPDATE_NOTIFICATION_TEMPLATES,
            Permission::ARCHIVE_NOTIFICATION_TEMPLATES] as $permission) {
            $this->revoke($permission);
        }
        $this->assertSame([], app(\App\Services\RolePermissions\RolePermissionMatrixSync::class)->sync(false, false)['add']);
        $this->grant(Permission::VIEW_NOTIFICATION_TEMPLATES);
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->getJson(self::URL)->assertForbidden();
    }

    public function test_patient_from_different_clinic_cannot_resolve_content(): void
    {
        $patient = new Patient();
        $patient->clinic_id = 51;
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(NotificationTemplates::class)->forPatient($this->actor, Clinic::findOrFail(50), $patient,
            'appointment_reminder', 'email', []);
    }

    public function test_demo_seed_search_filter_sort_and_paging(): void
    {
        DB::table('clinics')->where('id', 50)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoNotificationTemplateSeeder::class);
        $this->seed(DemoNotificationTemplateSeeder::class);
        $this->assertDatabaseCount('notification_templates', 1);
        $this->getJson(self::URL.'?q=demo&channel=email&status=inactive')->assertJsonPath('total', 1);
        $this->getJson(self::URL.'?status=active')->assertJsonPath('total', 0);
        for ($i = 0; $i < 10; ++$i) {
            NotificationTemplate::factory()->create(['clinic_id' => 50, 'event_code' => 'example_'.$i, 'subject' => 'A'.$i]);
        }
        $this->getJson(self::URL.'?sort=subject')->assertJsonPath('data.0.subject', 'A0');
        $this->getJson(self::URL.'?sort=newest&page=2')->assertJsonCount(1, 'data');
    }
}
