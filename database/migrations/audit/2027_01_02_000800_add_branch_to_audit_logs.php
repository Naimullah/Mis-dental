<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * audit_logs.branch_id with its tenant key. Existing rows are not touched: they stay without a
 * branch and their signatures still verify. SQLite gets triggers, because adding a composite
 * foreign key there would rebuild an append-only table.
 */
return new class extends Migration
{
    private const INDEX = 'audit_logs_branch_timeline';

    public function up(): void
    {
        $driver = DB::getDriverName();

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->index(['scope', 'clinic_id', 'branch_id', 'occurred_at'], self::INDEX);
        });

        if ($driver !== 'sqlite') {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->foreign(['clinic_id', 'branch_id'], 'audit_logs_branch_fk')
                    ->references(['clinic_id', 'id'])->on('clinic_branches')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
            // A composite key is skipped while clinic_id is empty, so that case needs its own check.
            DB::statement('ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_branch_needs_clinic CHECK (branch_id IS NULL OR clinic_id IS NOT NULL)');

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_logs_branch_tenant BEFORE INSERT ON audit_logs
            WHEN NEW.branch_id IS NOT NULL AND NOT EXISTS
                (SELECT 1 FROM clinic_branches WHERE id = NEW.branch_id AND clinic_id = NEW.clinic_id)
            BEGIN SELECT RAISE(ABORT, 'Audit branch does not belong to the clinic'); END
            SQL);
        foreach (['delete' => 'DELETE', 'update' => 'UPDATE OF id, clinic_id'] as $name => $operation) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER clinic_branches_audit_restrict_{$name} BEFORE {$operation} ON clinic_branches
                WHEN EXISTS (SELECT 1 FROM audit_logs WHERE branch_id = OLD.id)
                BEGIN SELECT RAISE(ABORT, 'Branch has audit history'); END
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('audit_logs')->whereNotNull('branch_id')->exists()) {
            throw new RuntimeException('Rollback refused: audit events carry a branch and would no longer verify.');
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach (['audit_logs_branch_tenant', 'clinic_branches_audit_restrict_delete', 'clinic_branches_audit_restrict_update'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        } else {
            DB::statement('ALTER TABLE audit_logs DROP CONSTRAINT audit_logs_branch_needs_clinic');
            Schema::table('audit_logs', fn (Blueprint $table) => $table->dropForeign('audit_logs_branch_fk'));
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
            $table->dropColumn('branch_id');
        });
    }
};
