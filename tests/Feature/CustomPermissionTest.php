<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\CustomPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/permissions';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $connection = DB::connection();
        $this->assertSame('sqlite', $connection->getConfig('driver'));
        $this->assertSame(':memory:', $connection->getConfig('database'));
        $this->assertEmpty($connection->getConfig('read'));
        $this->assertEmpty($connection->getConfig('write'));
    }

    public function test_only_platform_definition_maintainers_can_manage_custom_permissions(): void
    {
        $this->withoutVite();
        $url = self::URL;
        $this->post($url)->assertRedirect(route('login'));
        $viewer = User::factory()->create();
        $maintainer = User::factory()->create();
        $clinic = User::factory()->create(['scope' => 'clinic']);
        config([
            'permissions.viewer_ids' => [(string) $viewer->id],
            'permissions.translation_maintainer_ids' => [(string) $viewer->id],
            'permissions.definition_maintainer_ids' => [(string) $maintainer->id, (string) $clinic->id],
        ]);
        $this->actingAs($viewer)->post($url)->assertForbidden();
        $this->actingAs($clinic)->post($url)->assertForbidden();
        $this->actingAs($maintainer);

        $input = ['code' => 'Custom.Reporting.View', 'description' => '  View reports.  ', 'sensitivity' => 'medium'];
        $this->postJson($url, array_replace($input, ['code' => Permission::VIEW_CATALOG, 'sensitivity' => 'unknown']))
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'sensitivity']);
        $this->from($url)->post($url, $input)->assertRedirect($url);
        $permission = Permission::query()->sole();
        $this->assertSame('custom.reporting.view', $permission->code);
        $this->assertSame('View reports.', $permission->description);
        $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('canManageDefinitions', true)->where('editablePermissionIds', [$permission->id]));
        $record = $url.'/'.$permission->id;
        $this->putJson($record, ['code' => 'custom.renamed', 'description' => 'Updated', 'sensitivity' => 'high'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->put($record, ['description' => 'Updated', 'sensitivity' => 'high'])->assertRedirect();
        $this->assertDatabaseHas('permissions', [
            'id' => $permission->id, 'code' => $permission->code, 'description' => 'Updated', 'sensitivity' => 'high',
        ]);

        DB::table('locales')->insert(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        $translation = ['permission_id' => $permission->id, 'locale_code' => 'en', 'display_name' => 'Reports'];
        DB::table('permission_translations')->insert($translation);
        $this->deleteJson($record)->assertUnprocessable()->assertJsonValidationErrors('permission');
        $this->assertDatabaseHas('permission_translations', $translation);
        DB::table('permission_translations')->where('permission_id', $permission->id)->delete();

        $this->actingAs($viewer)->delete($record)->assertForbidden();
        $this->actingAs($maintainer)->delete($record)->assertRedirect();
        $this->assertDatabaseMissing('permissions', ['id' => $permission->id, 'deleted_at' => null]);
        $removal = AuditLog::query()->where('action', 'permission.deleted')->sole();
        $this->assertTrue(app(AuditTrail::class)->verify($removal));
        $this->assertDatabaseHas('audit_log_changes', [
            'audit_log_id' => $removal->id, 'field' => 'code', 'old_value' => $permission->code, 'new_value' => null,
        ]);
    }

    public function test_source_controlled_codes_are_protected_even_in_the_custom_namespace(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $maintainer = User::factory()->create();

        $this->actingAs($maintainer);

        config([
            'permissions.definition_maintainer_ids' => [
                (string) $maintainer->id,
            ],
        ]);

        $originalCatalog = config('permissions.definitions');

        $definition = [
            'code' => 'custom.reserved',
            'description' => 'Source definition',
            'sensitivity' => 'low',
        ];

        config([
            'permissions.definitions' => [
                ...$originalCatalog,
                $definition,
            ],
        ]);

        /*
         * Reserved source-controlled codes cannot be created
         * through the ordinary custom permission interface.
         */
        $this->postJson(self::URL, $definition)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        /*
         * Synchronization must fail until the reserved code
         * has been registered.
         */
        $this->artisan('permissions:sync', ['--apply' => true])
            ->assertFailed();

        $this->assertDatabaseMissing('permissions', [
            'code' => 'custom.reserved',
        ]);

        /*
         * Simulate an approved registry extension exclusively
         * inside the disposable test database.
         */
        DB::transaction(function (): void {
            DB::unprepared(
                'DROP TRIGGER protected_permission_codes_no_insert'
            );

            DB::table('protected_permission_codes')->insert([
                'code' => 'custom.reserved',
            ]);

            DB::unprepared(<<<'SQL'
            CREATE TRIGGER protected_permission_codes_no_insert
            BEFORE INSERT ON protected_permission_codes
            FOR EACH ROW
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Protected permission registry is immutable'
                );
            END
        SQL);
        });

        $this->assertDatabaseHas('protected_permission_codes', [
            'code' => 'custom.reserved',
        ]);

        /*
         * Registered catalog synchronization is permitted.
         */
        $this->artisan('permissions:sync', ['--apply' => true])
            ->assertSuccessful();

        /*
         * Both platform and reserved custom codes are protected.
         */
        foreach ([Permission::VIEW_CATALOG, 'custom.reserved'] as $code) {
            $permission = Permission::query()
                ->where('code', $code)
                ->firstOrFail();

            $record = self::URL.'/'.$permission->id;

            $this->put($record, [
                'description' => 'Changed',
                'sensitivity' => 'low',
            ])->assertForbidden();

            $this->delete($record)->assertForbidden();

            $this->assertDatabaseHas('permissions', [
                'id' => $permission->id,
                'code' => $code,
                'description' => $permission->description,
            ]);
        }

        /*
         * Removing the reserved code from configuration must
         * not remove database registry protection.
         */
        config([
            'permissions.definitions' => $originalCatalog,
        ]);

        $permission = Permission::query()
            ->where('code', 'custom.reserved')
            ->firstOrFail();

        $record = self::URL.'/'.$permission->id;

        $this->put($record, [
            'description' => 'Unauthorized change',
            'sensitivity' => 'medium',
        ])->assertForbidden();

        $this->delete($record)->assertForbidden();

        try {
            DB::transaction(fn () => DB::table('permissions')->where('id', $permission->id)->delete());
            $this->fail('The database allowed removal of a reserved custom permission.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Protected permission cannot be deleted', $exception->getMessage());
        }

        $this->assertDatabaseHas('permissions', [
            'id' => $permission->id,
            'code' => 'custom.reserved',
            'description' => 'Source definition',
            'sensitivity' => 'low',
        ]);
    }

    public function test_definition_service_checks_maintainer_authority_and_current_account_state(): void
    {
        $service = app(CustomPermissions::class);
        $ordinary = User::factory()->create();
        $maintainer = User::factory()->create();
        config([
            'roles.maintainer_ids' => [(string) $ordinary->id],
            'permissions.definition_maintainer_ids' => [(string) $maintainer->id],
        ]);
        $input = ['code' => 'custom.reporting.read', 'description' => 'Read reports.', 'sensitivity' => 'low'];
        $record = new Permission;
        $service->save($maintainer, $record, $input);
        User::query()->whereKey($maintainer->id)->update(['is_active' => false]);

        foreach ([
            fn () => $service->save($ordinary, new Permission, [...$input, 'code' => 'custom.reporting.write']),
            fn () => $service->save($ordinary, $record, ['description' => 'Changed', 'sensitivity' => 'high']),
            fn () => $service->remove($ordinary, $record),
            fn () => $service->remove($maintainer, $record),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An unauthorized definition change succeeded.');
            } catch (AuthorizationException) {
                $this->assertDatabaseHas('permissions', ['id' => $record->id, ...$input]);
            }
        }
        $this->assertDatabaseCount('permissions', 1);
        $this->assertDatabaseCount('audit_logs', 5);
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'permission.definition_write_refused')->count());
    }

    public function test_referenced_definitions_are_not_deletable_and_denials_are_audited(): void
    {
        $this->withoutVite();
        $maintainer = User::factory()->create();
        $other = User::factory()->create();
        config(['permissions.definition_maintainer_ids' => [(string) $maintainer->id]]);
        $this->actingAs($maintainer);
        $this->post(self::URL, [
            'code' => 'custom.referenced.read', 'description' => 'Original', 'sensitivity' => 'low',
        ])->assertRedirect();
        $permission = Permission::query()->sole();
        $url = self::URL.'/'.$permission->id;
        $role = DB::table('roles')->insertGetId(['code' => 'assigned_role', 'name' => 'Assigned', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        try {
            DB::transaction(function () use ($permission): void {
                DB::table('permissions')->where('id', $permission->id)->delete();
                $this->fail('The SQLite foreign key allowed removal of a referenced permission.');
            });
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('editablePermissionIds', [$permission->id])->where('deletablePermissionIds', []));
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('permission');
        $this->assertDatabaseHas('role_permissions', ['role_id' => $role, 'permission_id' => $permission->id]);
        $this->putJson($url, ['id' => 999, 'description' => 'Denied', 'sensitivity' => 'low'])
            ->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->put($url, ['description' => 'Updated', 'sensitivity' => 'high'])->assertRedirect();
        $updateId = DB::table('audit_logs')->where('action', 'permission.updated')->sole()->id;
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $updateId, 'field' => 'description', 'old_value' => 'Original', 'new_value' => 'Updated']);
        $this->actingAs($other)->deleteJson($url)->assertForbidden();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'permission.definition_write_refused', 'result' => 'failure', 'actor_id' => $other->id, 'entity_id' => (string) $permission->id,
        ]);
        $this->assertModelExists($permission);
        $reasons = DB::table('audit_log_changes')->where('field', 'reason')->pluck('new_value')->all();
        $this->assertEqualsCanonicalizing(['referenced_definition', 'immutable_identifier', 'unauthorized'], $reasons);
        foreach (AuditLog::query()->where('entity_type', 'permission')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_permission_audit_detail_signatures_verify_and_detect_changed_fields(): void
    {
        $maintainer = User::factory()->create();
        config(['permissions.definition_maintainer_ids' => [(string) $maintainer->id]]);
        $this->actingAs($maintainer);
        $this->post(self::URL, [
            'code' => 'custom.audit_detail.read', 'description' => 'Original', 'sensitivity' => 'low',
        ])->assertRedirect();
        $permission = Permission::query()->sole();
        $this->put(self::URL.'/'.$permission->id, [
            'description' => 'Updated', 'sensitivity' => 'low',
        ])->assertRedirect();

        $trail = app(AuditTrail::class);
        $created = AuditLog::query()->where('action', 'permission.created')->sole();
        $updated = AuditLog::query()->where('action', 'permission.updated')->sole();
        $creation = (array) DB::table('audit_log_changes')->where('audit_log_id', $created->id)
            ->where('field', 'description')->sole();
        $change = (array) DB::table('audit_log_changes')->where('audit_log_id', $updated->id)
            ->where('field', 'description')->sole();

        $this->assertNull($creation['old_value']);
        $this->assertSame('Original', $creation['new_value']);
        $this->assertTrue($trail->verifyChange($creation));
        $this->assertSame('Original', $change['old_value']);
        $this->assertSame('Updated', $change['new_value']);
        $this->assertTrue($trail->verifyChange($change));
        $this->assertTrue($trail->verifyChange(array_reverse($change, preserve_keys: true)));

        foreach ([
            'audit_log_id' => $created->id,
            'field' => 'sensitivity',
            'old_value' => 'Changed original',
            'new_value' => null,
            'integrity_hash' => $creation['integrity_hash'],
        ] as $field => $alteredValue) {
            $this->assertFalse($trail->verifyChange([...$change, $field => $alteredValue]), $field);
        }
    }

    public function test_audit_detail_replacement_guard_preserves_signed_rows_and_existing_guards(): void
    {
        $migration = require database_path('migrations/audit/2026_12_03_000000_protect_audit_log_changes_from_replacement.php');
        $recursiveTriggers = (int) DB::scalar('PRAGMA recursive_triggers');
        DB::statement('PRAGMA recursive_triggers = OFF');

        try {
            $migration->down();
            $existingTriggers = ['audit_log_changes_no_delete', 'audit_log_changes_no_update'];
            $triggers = DB::table('sqlite_schema')->where('type', 'trigger')
                ->where('tbl_name', 'audit_log_changes')->orderBy('name');
            $this->assertSame($existingTriggers, $triggers->pluck('name')->all());

            $trail = app(AuditTrail::class);
            $eventId = $trail->record('permission.updated', 'permission', '1');
            $trail->recordChanges($eventId, ['description' => ['Original', 'Updated']]);
            $details = DB::table('audit_log_changes')->where('audit_log_id', $eventId);
            $description = (clone $details)->where('field', 'description');
            $original = (array) $description->sole();
            $this->assertTrue($trail->verifyChange($original));

            $migration->up();
            $this->assertSame(0, (int) DB::scalar('PRAGMA recursive_triggers'));
            $this->assertSame([
                'audit_log_changes_no_delete', 'audit_log_changes_no_replace', 'audit_log_changes_no_update',
            ], $triggers->pluck('name')->all());

            $operations = [
                'plain duplicate' => fn () => DB::table('audit_log_changes')->insert($original),
                'replacement' => fn () => DB::statement(
                    'INSERT OR REPLACE INTO audit_log_changes (audit_log_id, field, old_value, new_value, integrity_hash) VALUES (?, ?, ?, ?, ?)',
                    [$eventId, 'description', 'Original', 'Replacement', $original['integrity_hash']],
                ),
                'update' => fn () => (clone $description)->update(['new_value' => 'Changed']),
                'delete' => fn () => (clone $description)->delete(),
            ];
            foreach ($operations as $operation => $write) {
                try {
                    DB::transaction($write);
                    $this->fail("Audit detail accepted {$operation}.");
                } catch (QueryException $exception) {
                    $this->assertStringContainsString('Audit changes are append-only', $exception->getMessage(), $operation);
                }
                $this->assertSame($original, (array) $description->sole());
            }

            $trail->recordChanges($eventId, ['sensitivity' => ['low', 'high']]);
            $newDetail = (array) (clone $details)->where('field', 'sensitivity')->sole();
            $this->assertTrue($trail->verifyChange($newDetail));

            $migration->down();
            $this->assertSame($existingTriggers, $triggers->pluck('name')->all());
            $this->assertSame($original, (array) $description->sole());
            $this->assertSame($newDetail, (array) (clone $details)->where('field', 'sensitivity')->sole());
            $this->assertTrue($trail->verifyChange((array) $description->sole()));
        } finally {
            DB::statement('PRAGMA recursive_triggers = '.($recursiveTriggers ? 'ON' : 'OFF'));
        }
    }

    public function test_signed_base_events_survive_when_audit_detail_storage_is_unavailable(): void
    {
        $maintainer = User::factory()->create();
        config(['permissions.definition_maintainer_ids' => [(string) $maintainer->id]]);
        $this->actingAs($maintainer);
        Schema::rename('audit_log_changes', 'test_unavailable_audit_log_changes');

        try {
            $this->post(self::URL, [
                'code' => 'custom.without_details.read', 'description' => 'Test definition', 'sensitivity' => 'low',
            ])->assertRedirect();
            $permission = Permission::query()->sole();
            $this->putJson(self::URL.'/'.$permission->id, [
                'code' => 'custom.changed.read', 'description' => 'Test definition', 'sensitivity' => 'low',
            ])->assertUnprocessable()->assertJsonValidationErrors('code');

            $events = AuditLog::query()->where('entity_type', 'permission')->orderBy('id')->get();
            $this->assertSame(['permission.created', 'permission.definition_write_refused'], $events->pluck('action')->all());
            foreach ($events as $log) {
                $this->assertSame($maintainer->id, (int) $log->actor_id);
                $this->assertTrue(app(AuditTrail::class)->verify($log));
            }
            $this->assertDatabaseCount('test_unavailable_audit_log_changes', 0);
            $this->assertSame('custom.without_details.read', $permission->fresh()->code);
        } finally {
            Schema::rename('test_unavailable_audit_log_changes', 'audit_log_changes');
        }
    }
}
