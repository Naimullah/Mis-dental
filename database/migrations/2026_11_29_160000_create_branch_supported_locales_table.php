<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('clinic_branches as b')->whereNotNull('b.default_locale_code')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clinic_supported_locales as c')
                ->join('locales as l', 'l.code', '=', 'c.locale_code')
                ->whereColumn('c.clinic_id', 'b.clinic_id')->whereColumn('c.locale_code', 'b.default_locale_code')
                ->where('c.is_enabled', true)->where('l.is_active', true))->exists()) {
            throw new RuntimeException('Resolve unsupported branch defaults before migrating branch supported locales.');
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $booleanChecks = $sqlite ? 'CHECK (is_enabled IN (0, 1)), CHECK (is_default IN (0, 1)),' : '';
        DB::statement(<<<SQL
            CREATE TABLE branch_supported_locales (
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                is_enabled BOOLEAN NOT NULL,
                is_default BOOLEAN NOT NULL,
                {$booleanChecks}
                CHECK (NOT is_default OR is_enabled),
                PRIMARY KEY (clinic_id, branch_id, locale_code),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, locale_code) REFERENCES clinic_supported_locales(clinic_id, locale_code) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX branch_supported_locales_one_default ON branch_supported_locales (branch_id) WHERE is_default');
        DB::statement('CREATE INDEX branch_supported_locales_clinic_locale_idx ON branch_supported_locales (clinic_id, locale_code)');
        DB::statement('INSERT INTO branch_supported_locales (clinic_id, branch_id, locale_code, is_enabled, is_default)
            SELECT clinic_id, id, default_locale_code, TRUE, TRUE FROM clinic_branches WHERE default_locale_code IS NOT NULL');

        $sync = <<<'SQL'
            UPDATE branch_supported_locales SET is_default = FALSE
                WHERE clinic_id = NEW.clinic_id AND branch_id = NEW.id AND is_default
                AND (NEW.default_locale_code IS NULL OR locale_code <> NEW.default_locale_code);
            INSERT INTO branch_supported_locales (clinic_id, branch_id, locale_code, is_enabled, is_default)
                SELECT NEW.clinic_id, NEW.id, NEW.default_locale_code, TRUE, TRUE
                WHERE NEW.default_locale_code IS NOT NULL
                ON CONFLICT (clinic_id, branch_id, locale_code) DO UPDATE SET is_enabled = TRUE, is_default = TRUE;
            SQL;

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER branch_locale_membership_insert AFTER INSERT ON clinic_branches BEGIN {$sync} END");
            DB::unprepared("CREATE TRIGGER branch_locale_membership_update AFTER UPDATE OF default_locale_code ON clinic_branches
                WHEN OLD.default_locale_code IS NOT NEW.default_locale_code BEGIN {$sync} END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION sync_branch_locale_membership() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                {$sync}
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER branch_locale_membership_insert AFTER INSERT ON clinic_branches
                FOR EACH ROW EXECUTE FUNCTION sync_branch_locale_membership();
            CREATE TRIGGER branch_locale_membership_update AFTER UPDATE OF default_locale_code ON clinic_branches
                FOR EACH ROW WHEN (OLD.default_locale_code IS DISTINCT FROM NEW.default_locale_code)
                EXECUTE FUNCTION sync_branch_locale_membership();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER branch_locale_membership_insert');
            DB::statement('DROP TRIGGER branch_locale_membership_update');
        } else {
            DB::statement('DROP TRIGGER branch_locale_membership_insert ON clinic_branches');
            DB::statement('DROP TRIGGER branch_locale_membership_update ON clinic_branches');
            DB::statement('DROP FUNCTION sync_branch_locale_membership()');
        }

        Schema::dropIfExists('branch_supported_locales');
    }
};
