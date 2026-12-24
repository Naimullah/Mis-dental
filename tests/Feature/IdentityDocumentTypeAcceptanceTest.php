<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Table 092, sheet step 6: a valid create and update succeed and are audited; a duplicate code is rejected. */
class IdentityDocumentTypeAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/platform/master-data/identity-document-types';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
        $this->admin = User::factory()->create(['scope' => 'platform']);
        $role = DB::table('roles')->insertGetId(['code' => 'idt_acc', 'name' => 'Document types', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $this->admin->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ([Permission::VIEW_IDENTITY_DOCUMENT_TYPES, Permission::CREATE_IDENTITY_DOCUMENT_TYPES, Permission::UPDATE_IDENTITY_DOCUMENT_TYPES] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $this->actingAs($this->admin);
    }

    public function test_a_valid_create_and_update_succeed_and_each_is_audited_by_the_signed_actor(): void
    {
        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Passport', 'optional_format_regex' => '[A-Z]\d{7}'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $id = (int) DB::table('identity_document_types')->where(['country_code' => 'AF', 'code' => 'PASSPORT'])->value('id');
        $this->assertGreaterThan(0, $id);

        $this->put(self::BASE."/$id", ['name' => 'Passport (machine readable)', 'optional_format_regex' => '[A-Z]\d{8}'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('identity_document_types', ['id' => $id, 'name' => 'Passport (machine readable)', 'optional_format_regex' => '[A-Z]\d{8}', 'code' => 'PASSPORT', 'is_active' => true]);

        $logs = AuditLog::where('entity_type', 'identity_document_type')->orderBy('id')->get();
        $this->assertSame(['identity_document_type.created', 'identity_document_type.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->admin->id, (int) $log->actor_id);
            $this->assertSame((string) $id, (string) $log->entity_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log), 'The audit entry is signed.');
        }
    }

    public function test_a_duplicate_code_in_the_same_country_is_rejected_everywhere_but_another_country_may_reuse_it(): void
    {
        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Passport'])->assertSessionHasNoErrors();
        $before = AuditLog::where('entity_type', 'identity_document_type')->count();

        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Duplicate'])->assertSessionHasErrors('code');

        try {
            app(IdentityDocumentTypeService::class)->create(['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Duplicate']);
            $this->fail('The service accepted a duplicate code.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('code', $error->errors());
        }

        try {
            DB::table('identity_document_types')->insert(['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Direct', 'is_active' => 1]);
            $this->fail('The database accepted a duplicate code.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('identity_document_types', $error->getMessage());
        }

        $this->assertSame(1, DB::table('identity_document_types')->where(['country_code' => 'AF', 'code' => 'PASSPORT'])->count());
        $this->assertSame($before, AuditLog::where('entity_type', 'identity_document_type')->count(), 'A refused duplicate leaves no change record.');

        $this->post(self::BASE, ['country_code' => 'PK', 'code' => 'PASSPORT', 'name' => 'Passport'])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('identity_document_types')->where('code', 'PASSPORT')->count());
    }
}
