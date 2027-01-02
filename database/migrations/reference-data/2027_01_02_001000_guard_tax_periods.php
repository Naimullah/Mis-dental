<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const INVALID = <<<'SQL'
        typeof(NEW.rate_percent) NOT IN ('real','integer') OR NEW.rate_percent NOT BETWEEN 0 AND 100
        OR round(NEW.rate_percent,5) <> NEW.rate_percent
        OR date(NEW.effective_from,'+0 days') IS NOT NEW.effective_from
        OR date(NEW.effective_to,'+0 days') IS NOT NEW.effective_to
        OR NEW.effective_to < NEW.effective_from
        SQL;

    private const OVERLAP = <<<'SQL'
        EXISTS (SELECT 1 FROM tax_codes t WHERE t.country_code=NEW.country_code AND t.code=NEW.code
            AND (t.effective_to IS NULL OR t.effective_to >= NEW.effective_from)
            AND (NEW.effective_to IS NULL OR t.effective_from <= NEW.effective_to)
            AND t.id <> NEW.id)
        SQL;

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Native range exclusion serializes conflicting writers, including direct SQL.
            DB::statement('CREATE TYPE tax_code_key AS RANGE (subtype = text, collation = "C")');
            DB::statement("ALTER TABLE tax_codes ADD CONSTRAINT tax_period_exclusion EXCLUDE USING gist
                (tax_code_key(country_code::text || ':' || code, country_code::text || ':' || code, '[]') WITH &&,
                 daterange(effective_from, effective_to, '[]') WITH &&)");
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION guard_tax_history() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP='DELETE' OR OLD.id<>NEW.id OR OLD.country_code<>NEW.country_code OR OLD.code<>NEW.code
                        OR OLD.rate_percent<>NEW.rate_percent OR OLD.effective_from<>NEW.effective_from
                        OR (OLD.effective_to IS NOT NULL AND NEW.effective_to IS DISTINCT FROM OLD.effective_to) THEN
                        RAISE EXCEPTION 'Immutable tax history';
                    END IF;
                    RETURN NEW;
                END; $$;
                CREATE TRIGGER tax_history BEFORE UPDATE OR DELETE ON tax_codes FOR EACH ROW EXECUTE FUNCTION guard_tax_history();
                SQL);

            return;
        }

        DB::transaction(function (): void {
            $check = self::INVALID.' OR '.self::OVERLAP;
            if (DB::selectOne("SELECT id FROM tax_codes AS NEW WHERE $check LIMIT 1")) {
                throw new RuntimeException('Resolve invalid or overlapping tax periods before migrating.');
            }
            foreach (['insert', 'update'] as $action) {
                DB::statement("CREATE TRIGGER tax_period_{$action} BEFORE {$action} ON tax_codes
                    WHEN $check BEGIN SELECT RAISE(ABORT,'Invalid or overlapping tax period'); END");
            }
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tax_no_replace BEFORE INSERT ON tax_codes
                WHEN EXISTS (SELECT 1 FROM tax_codes WHERE id=NEW.id)
                BEGIN SELECT RAISE(ABORT,'Immutable tax history'); END;
                CREATE TRIGGER tax_history BEFORE UPDATE ON tax_codes
                WHEN OLD.id<>NEW.id OR OLD.country_code<>NEW.country_code OR OLD.code<>NEW.code
                    OR OLD.rate_percent<>NEW.rate_percent OR OLD.effective_from<>NEW.effective_from
                    OR (OLD.effective_to IS NOT NULL AND OLD.effective_to IS NOT NEW.effective_to)
                BEGIN SELECT RAISE(ABORT,'Immutable tax history'); END;
                CREATE TRIGGER tax_retain BEFORE DELETE ON tax_codes
                BEGIN SELECT RAISE(ABORT,'Immutable tax history'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER tax_history ON tax_codes');
            DB::statement('DROP FUNCTION guard_tax_history()');
            DB::statement('ALTER TABLE tax_codes DROP CONSTRAINT tax_period_exclusion');
            DB::statement('DROP TYPE tax_code_key');

            return;
        }
        foreach (['tax_period_insert', 'tax_period_update', 'tax_history', 'tax_retain', 'tax_no_replace'] as $name) {
            DB::statement("DROP TRIGGER IF EXISTS {$name}");
        }
    }
};
