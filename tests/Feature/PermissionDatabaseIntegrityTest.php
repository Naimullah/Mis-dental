<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermissionDatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

public function test_permission_code_rejects_invalid_formats(): void
{
    $invalidCodes = [
        '',
        'custom',
        'Custom.read',
        'CUSTOM.read',
        'custom.Read',
        'custom..read',
        '.custom.read',
        'custom.read.',
        'custom.1read',
        'custom._read',
        'custom.read-write',
        'custom.read write',
        ' custom.read',
        'custom.read ',
        'custom/read',
        'custom@read',
        "custom.read\0hidden",
    ];

    foreach ($invalidCodes as $code) {
        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')->insert([
                'code' => $code,
                'description' => 'Test definition',
                'sensitivity' => 'low',
            ]),
            'Invalid permission definition'
        );
    }

    $this->assertDatabaseCount('permissions', 0);
}

public function test_permission_code_accepts_valid_formats(): void
{
    $validCodes = [
        'custom.read',
        'custom.reporting.read',
        'custom.reporting.read_2026',
        'platform.example.read',
        'custom.a1',
    ];

    foreach ($validCodes as $code) {
        $id = $this->createPermission($code);

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => $code,
        ]);
    }

    $this->assertDatabaseCount(
        'permissions',
        count($validCodes)
    );
}

public function test_permission_code_length_boundary(): void
{
    $validCode = 'custom.'.str_repeat('a', 113);
    $invalidCode = 'custom.'.str_repeat('b', 114);

    $this->assertSame(120, strlen($validCode));
    $this->assertSame(121, strlen($invalidCode));

    $id = $this->createPermission($validCode);

    $this->assertDatabaseHas('permissions', [
        'id' => $id,
        'code' => $validCode,
    ]);

    $this->assertDatabaseRejected(
        fn () => $this->createPermission($invalidCode),
        'Invalid permission definition'
    );

    $this->assertDatabaseMissing('permissions', [
        'code' => $invalidCode,
    ]);
}

public function test_permission_description_length_boundary(): void
{
    $validDescription = str_repeat('a', 255);
    $invalidDescription = str_repeat('b', 256);

    $id = $this->createPermission();

    DB::table('permissions')
        ->where('id', $id)
        ->update([
            'description' => $validDescription,
        ]);

    $this->assertDatabaseHas('permissions', [
        'id' => $id,
        'description' => $validDescription,
    ]);

    $this->assertDatabaseRejected(
        fn () => DB::table('permissions')
            ->where('id', $id)
            ->update([
                'description' => $invalidDescription,
            ]),
        'Invalid permission definition'
    );

    $this->assertDatabaseHas('permissions', [
        'id' => $id,
        'description' => $validDescription,
    ]);

    $this->assertDatabaseRejected(
        fn () => DB::table('permissions')->insert([
            'code' => 'custom.description.invalid',
            'description' => $invalidDescription,
            'sensitivity' => 'low',
        ]),
        'Invalid permission definition'
    );
}

public function test_permission_description_rejects_null_bytes(): void
{
    $id = $this->createPermission();

    $this->assertDatabaseRejected(
        fn () => DB::table('permissions')
            ->where('id', $id)
            ->update([
                'description' => "Valid text\0Hidden text",
            ]),
        'Invalid permission definition'
    );

    $this->assertDatabaseRejected(
        fn () => DB::table('permissions')->insert([
            'code' => 'custom.description.invalid',
            'description' => "Valid text\0Hidden text",
            'sensitivity' => 'low',
        ]),
        'Invalid permission definition'
    );

    $this->assertDatabaseHas('permissions', [
        'id' => $id,
        'description' => 'Integrity test definition',
    ]);
}

public function test_permission_sensitivity_accepts_only_approved_values(): void
{
    $id = $this->createPermission();

    foreach (['low', 'medium', 'high', 'critical'] as $value) {
        DB::table('permissions')
            ->where('id', $id)
            ->update([
                'sensitivity' => $value,
            ]);

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'sensitivity' => $value,
        ]);
    }

    foreach (['', 'unknown', 'HIGH', 'urgent'] as $value) {
        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')
                ->where('id', $id)
                ->update([
                    'sensitivity' => $value,
                ]),
            'permissions_sensitivity_check'
        );
    }

    $this->assertDatabaseHas('permissions', [
        'id' => $id,
        'sensitivity' => 'critical',
    ]);
}

public function test_permission_description_rejects_empty_and_blank_values(): void
{
    $id = $this->createPermission();

    foreach (['', ' ', '     '] as $description) {
        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')
                ->where('id', $id)
                ->update([
                    'description' => $description,
                ]),
            'permissions_description_check'
        );
    }

    $this->assertDatabaseHas('permissions', [
        'id' => $id,
        'description' => 'Integrity test definition',
    ]);
}

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());

        $connection = DB::connection();

        $this->assertSame(
            'sqlite',
            $connection->getConfig('driver')
        );

        $this->assertSame(
            ':memory:',
            $connection->getConfig('database')
        );

        $this->assertSame(
            ':memory:',
            $connection->getDatabaseName()
        );

        $this->assertEmpty($connection->getConfig('read'));
        $this->assertEmpty($connection->getConfig('write'));
    }

    private function createPermission(
        string $code = 'custom.integrity.read'
    ): int {
        return DB::table('permissions')->insertGetId([
            'code' => $code,
            'description' => 'Integrity test definition',
            'sensitivity' => 'low',
        ]);
    }

    private function assertDatabaseRejected(
        Closure $operation,
        string $expectedMessage
    ): void {
        try {
            DB::transaction($operation);

            $this->fail(
                'The database accepted a prohibited operation.'
            );
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                $expectedMessage,
                $exception->getMessage()
            );
        }
    }

    public function test_permission_id_is_immutable(): void
    {
        $id = $this->createPermission();

        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')
                ->where('id', $id)
                ->update(['id' => $id + 1000]),
            'Permission identifiers are immutable'
        );

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => 'custom.integrity.read',
        ]);
    }

    public function test_permission_code_is_immutable(): void
    {
        $id = $this->createPermission();

        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')
                ->where('id', $id)
                ->update([
                    'code' => 'custom.integrity.changed',
                ]),
            'Permission identifiers are immutable'
        );

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => 'custom.integrity.read',
        ]);
    }

    public function test_permission_metadata_can_be_updated(): void
    {
        $id = $this->createPermission();

        $affected = DB::table('permissions')
            ->where('id', $id)
            ->update([
                'description' => 'Updated definition',
                'sensitivity' => 'critical',
            ]);

        $this->assertSame(1, $affected);

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => 'custom.integrity.read',
            'description' => 'Updated definition',
            'sensitivity' => 'critical',
        ]);
    }

    public function test_destructive_replacement_by_code_is_rejected(): void
    {
        $id = $this->createPermission();

        $this->assertDatabaseRejected(
            fn () => DB::statement(
                'INSERT OR REPLACE INTO permissions
                 (code, description, sensitivity)
                 VALUES (?, ?, ?)',
                [
                    'custom.integrity.read',
                    'Replacement definition',
                    'critical',
                ]
            ),
            'UNIQUE constraint failed: permissions.code'
        );

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => 'custom.integrity.read',
            'description' => 'Integrity test definition',
            'sensitivity' => 'low',
        ]);
    }

    public function test_destructive_replacement_by_id_is_rejected(): void
    {
        $id = $this->createPermission();

        $this->assertDatabaseRejected(
            fn () => DB::statement(
                'INSERT OR REPLACE INTO permissions
                 (id, code, description, sensitivity)
                 VALUES (?, ?, ?, ?)',
                [
                    $id,
                    'custom.integrity.replacement',
                    'Replacement definition',
                    'critical',
                ]
            ),
            'UNIQUE constraint failed: permissions.id'
        );

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => 'custom.integrity.read',
            'description' => 'Integrity test definition',
            'sensitivity' => 'low',
        ]);

        $this->assertDatabaseMissing('permissions', [
            'code' => 'custom.integrity.replacement',
        ]);
    }

    public function test_protected_permission_cannot_be_deleted(): void
    {
        $code = DB::table('protected_permission_codes')
            ->orderBy('code')
            ->value('code');

        $this->assertNotNull($code);

        $id = $this->createPermission($code);

        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')
                ->where('id', $id)
                ->delete(),
            'Protected permission cannot be deleted'
        );

        $this->assertDatabaseHas('permissions', [
            'id' => $id,
            'code' => $code,
        ]);
    }

    public function test_unreferenced_custom_permission_can_be_deleted(): void
    {
        $id = $this->createPermission();

        $affected = DB::table('permissions')
            ->where('id', $id)
            ->delete();

        $this->assertSame(1, $affected);

        $this->assertDatabaseMissing('permissions', [
            'id' => $id,
        ]);
    }

    #[DataProvider('referencingTables')]
    public function test_each_reference_independently_prevents_permission_removal(string $table): void
    {
        $permissionId = $this->createPermission();
        $reference = ['permission_id' => $permissionId];

        if ($table === 'permission_translations') {
            DB::table('locales')->insert([
                'code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true,
            ]);
            $reference += ['locale_code' => 'en', 'display_name' => 'Integrity test permission'];
        } else {
            $roleId = DB::table('roles')->insertGetId([
                'code' => 'integrity_role', 'name' => 'Integrity test role', 'scope' => 'platform', 'is_system' => false,
            ]);
            $reference += ['role_id' => $roleId];
        }

        if ($table === 'role_permission_change_requests') {
            $reference += $this->changeRequestFields(User::factory()->create()->id);
        }

        if ($table === 'role_permission_change_audits') {
            $actorId = User::factory()->create()->id;
            // Point the required request at another definition to isolate the audit reference.
            $requestId = DB::table('role_permission_change_requests')->insertGetId([
                'role_id' => $reference['role_id'],
                'permission_id' => $this->createPermission('custom.integrity.request'),
                ...$this->changeRequestFields($actorId),
            ]);
            $reference += [
                'change_request_id' => $requestId, 'performed_by' => $actorId,
                'operation' => 'assign', 'was_assigned' => false, 'is_assigned' => true,
            ];
        }

        DB::table($table)->insert($reference);

        $this->assertDatabaseRejected(
            fn () => DB::table('permissions')->where('id', $permissionId)->delete(),
            'FOREIGN KEY constraint failed: permission is referenced',
        );
        $this->assertDatabaseHas('permissions', ['id' => $permissionId, 'code' => 'custom.integrity.read']);
        $this->assertDatabaseHas($table, $reference);
    }

    /** @return array<string, array{string}> */
    public static function referencingTables(): array
    {
        return [
            'translation' => ['permission_translations'],
            'role assignment' => ['role_permissions'],
            'change request' => ['role_permission_change_requests'],
            'change audit' => ['role_permission_change_audits'],
        ];
    }

    /** @return array{requested_by: int, operation: string, reason: string, request_hash: string, expires_at: string} */
    private function changeRequestFields(int $actorId): array
    {
        return [
            'requested_by' => $actorId,
            'operation' => 'assign',
            'reason' => 'Permission integrity test',
            'request_hash' => str_repeat('a', 64),
            'expires_at' => '2040-01-01 00:00:00',
        ];
    }

    public function test_protected_registry_rejects_insert(): void
    {
        $this->assertDatabaseRejected(
            fn () => DB::table('protected_permission_codes')
                ->insert([
                    'code' => 'custom.integrity.reserved',
                ]),
            'Protected permission registry is immutable'
        );

        $this->assertDatabaseMissing(
            'protected_permission_codes',
            ['code' => 'custom.integrity.reserved']
        );
    }

    public function test_protected_registry_rejects_update(): void
    {
        $code = DB::table('protected_permission_codes')
            ->orderBy('code')
            ->value('code');

        $this->assertNotNull($code);

        $this->assertDatabaseRejected(
            fn () => DB::table('protected_permission_codes')
                ->where('code', $code)
                ->update([
                    'code' => 'custom.integrity.changed',
                ]),
            'Protected permission registry is immutable'
        );

        $this->assertDatabaseHas(
            'protected_permission_codes',
            ['code' => $code]
        );
    }

    public function test_protected_registry_rejects_delete(): void
    {
        $code = DB::table('protected_permission_codes')
            ->orderBy('code')
            ->value('code');

        $this->assertNotNull($code);

        $this->assertDatabaseRejected(
            fn () => DB::table('protected_permission_codes')
                ->where('code', $code)
                ->delete(),
            'Protected permission registry is immutable'
        );

        $this->assertDatabaseHas(
            'protected_permission_codes',
            ['code' => $code]
        );
    }
}
