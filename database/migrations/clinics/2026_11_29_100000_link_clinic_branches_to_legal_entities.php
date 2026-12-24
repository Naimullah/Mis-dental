<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const COLUMN = "    legal_entity_id BIGINT NULL,\n";

    private const LINK = ',
        CONSTRAINT clinic_branches_legal_entity_fk FOREIGN KEY (clinic_id, legal_entity_id)
            REFERENCES clinic_legal_entities (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT';

    public function up(): void
    {
        DB::transaction(function (): void {
            if (DB::getDriverName() === 'sqlite') {
                $this->rebuildSqlite(true);
            } else {
                DB::statement('ALTER TABLE clinic_branches ADD COLUMN legal_entity_id BIGINT NULL');
                DB::statement('ALTER TABLE clinic_branches ADD CONSTRAINT clinic_branches_legal_entity_fk FOREIGN KEY (clinic_id, legal_entity_id) REFERENCES clinic_legal_entities (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT');
            }

            DB::statement('CREATE INDEX clinic_branches_legal_entity_idx ON clinic_branches (clinic_id, legal_entity_id, status)');
            $registered = "SELECT 1 FROM clinic_legal_entities WHERE clinic_id = NEW.clinic_id AND id = NEW.legal_entity_id AND registration_status = 'registered'";
            $retirement = <<<'SQL'
                OLD.registration_status <> 'retired' AND NEW.registration_status = 'retired' AND EXISTS (
                    SELECT 1 FROM clinic_branches
                    WHERE clinic_id = OLD.clinic_id AND legal_entity_id = OLD.id AND status = 'active'
                )
                SQL;

            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER clinic_branches_require_entity_insert BEFORE INSERT ON clinic_branches
                    WHEN NEW.status = 'active' AND NOT EXISTS ({$registered})
                    BEGIN
                        SELECT RAISE(ABORT, 'Active branches require a registered same-clinic legal entity');
                    END
                    SQL);
                DB::unprepared(<<<SQL
                    CREATE TRIGGER clinic_branches_require_entity_update BEFORE UPDATE ON clinic_branches
                    WHEN NEW.status = 'active' AND (
                        OLD.status <> 'active' OR OLD.legal_entity_id IS NOT NEW.legal_entity_id OR OLD.clinic_id IS NOT NEW.clinic_id
                    ) AND NOT EXISTS ({$registered})
                    BEGIN
                        SELECT RAISE(ABORT, 'Active branches require a registered same-clinic legal entity');
                    END
                    SQL);
                DB::unprepared(<<<SQL
                    CREATE TRIGGER legal_entities_active_branch_guard BEFORE UPDATE ON clinic_legal_entities
                    WHEN {$retirement}
                    BEGIN
                        SELECT RAISE(ABORT, 'Active branches use this legal entity');
                    END
                    SQL);

                return;
            }

            $branchFunction = <<<'SQL'
                CREATE FUNCTION require_registered_branch_entity() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.status = NEW.status AND OLD.legal_entity_id IS NOT DISTINCT FROM NEW.legal_entity_id
                            AND OLD.clinic_id = NEW.clinic_id THEN
                            RETURN NEW;
                        END IF;
                    END IF;
                    IF NEW.status = 'active' THEN
                        PERFORM __REGISTERED__ FOR UPDATE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'Active branches require a registered same-clinic legal entity' USING ERRCODE = '23514';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$
                SQL;
            DB::unprepared(str_replace('__REGISTERED__', substr($registered, strlen('SELECT ')), $branchFunction));
            DB::statement('CREATE TRIGGER clinic_branches_require_entity BEFORE INSERT OR UPDATE ON clinic_branches FOR EACH ROW EXECUTE FUNCTION require_registered_branch_entity()');
            $entityFunction = <<<'SQL'
                CREATE FUNCTION guard_legal_entity_active_branches() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF __RETIREMENT__ THEN
                        RAISE EXCEPTION 'Active branches use this legal entity' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                $$
                SQL;
            DB::unprepared(str_replace('__RETIREMENT__', $retirement, $entityFunction));
            DB::statement('CREATE TRIGGER legal_entities_active_branch_guard BEFORE UPDATE ON clinic_legal_entities FOR EACH ROW EXECUTE FUNCTION guard_legal_entity_active_branches()');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('DROP INDEX clinic_branches_legal_entity_idx');
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('DROP TRIGGER legal_entities_active_branch_guard');
                DB::statement('DROP TRIGGER clinic_branches_require_entity_insert');
                DB::statement('DROP TRIGGER clinic_branches_require_entity_update');
                $this->rebuildSqlite(false);
            } else {
                DB::statement('DROP TRIGGER legal_entities_active_branch_guard ON clinic_legal_entities');
                DB::statement('DROP TRIGGER clinic_branches_require_entity ON clinic_branches');
                DB::statement('DROP FUNCTION guard_legal_entity_active_branches()');
                DB::statement('DROP FUNCTION require_registered_branch_entity()');
                DB::statement('ALTER TABLE clinic_branches DROP CONSTRAINT clinic_branches_legal_entity_fk, DROP COLUMN legal_entity_id');
            }
        });
    }

    /** SQLite cannot add a composite FK in place. Retain the original CHECKs, indexes and IDs. */
    private function rebuildSqlite(bool $link): void
    {
        $definitions = DB::table('sqlite_master')->where('tbl_name', 'clinic_branches')->whereNotNull('sql')->get(['type', 'sql']);
        $original = $definitions->firstWhere('type', 'table')?->sql;
        if (! is_string($original) || ! str_ends_with($original, ')') || (! $link && ! str_contains($original, self::LINK))) {
            throw new RuntimeException('Unexpected SQLite clinic_branches definition.');
        }

        $sequence = DB::table('sqlite_sequence')->where('name', 'clinic_branches')->value('seq');
        $columns = collect(DB::select('PRAGMA table_info(clinic_branches)'))
            ->pluck('name')->reject(fn (string $name): bool => $name === 'legal_entity_id')
            ->map(fn (string $name): string => '"'.str_replace('"', '""', $name).'"')->implode(', ');
        if ($link) {
            $anchor = '    CONSTRAINT clinic_branches_clinic_fk';
            $definition = str_replace($anchor, self::COLUMN.$anchor, $original, $inserted);
            if ($inserted !== 1) {
                throw new RuntimeException('Could not add the legal entity column to SQLite clinic_branches.');
            }
            $definition = rtrim(substr($definition, 0, -1)).self::LINK.')';
        } else {
            $definition = str_replace([self::COLUMN, self::LINK], '', $original);
        }
        $definition = preg_replace('/^CREATE TABLE "?clinic_branches"?\s*\(/i', 'CREATE TABLE clinic_branches_rebuild (', $definition, 1, $changed);
        if ($changed !== 1) {
            throw new RuntimeException('Could not rebuild the SQLite clinic_branches table.');
        }

        DB::statement($definition);
        DB::statement("INSERT INTO clinic_branches_rebuild ({$columns}) SELECT {$columns} FROM clinic_branches");
        DB::statement('DROP TABLE clinic_branches');
        DB::statement('ALTER TABLE clinic_branches_rebuild RENAME TO clinic_branches');
        foreach ($definitions->whereIn('type', ['index', 'trigger']) as $entry) {
            DB::unprepared($entry->sql);
        }
        if ($sequence !== null) {
            DB::table('sqlite_sequence')->updateOrInsert(['name' => 'clinic_branches'], ['seq' => $sequence]);
        }
    }
};
