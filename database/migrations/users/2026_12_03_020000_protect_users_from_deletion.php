<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P03.03 T02: accounts are deactivated, never deleted. A physical delete would silently
 * cascade to platform role assignments and passkeys. SQLite replacement writes remove rows
 * without firing delete triggers, so inserts and updates that would replace one are refused
 * too. A later migration that rebuilds the users table must recreate these triggers.
 * PostgreSQL protection is deferred.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        'users_prevent_deletion',
        'users_prevent_insert_replacement',
        'users_prevent_update_replacement',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER users_prevent_deletion
                BEFORE DELETE ON users
                BEGIN
                    SELECT RAISE(ABORT, 'User accounts cannot be deleted');
                END
                SQL);

            // The messages mirror SQLite's own, so duplicates are still reported as such.
            foreach (['INSERT' => '', 'UPDATE' => 'id <> OLD.id AND '] as $operation => $others) {
                $name = 'users_prevent_'.strtolower($operation).'_replacement';
                $checks = '';
                foreach (['id', 'username', 'email'] as $column) {
                    $checks .= "SELECT RAISE(ABORT, 'UNIQUE constraint failed: users.{$column}')
                        WHERE EXISTS (SELECT 1 FROM users WHERE {$others}{$column} = NEW.{$column});\n";
                }
                $event = $operation === 'UPDATE' ? 'UPDATE OF id, username, email' : $operation;
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON users BEGIN {$checks} END");
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (self::TRIGGERS as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }
};
