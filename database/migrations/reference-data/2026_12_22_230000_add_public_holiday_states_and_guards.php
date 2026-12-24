<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table 093 public_holidays. No column change and no `deleted_at` (a holiday is cancelled, never deleted).
 *
 * Existing rows move to the new states: active becomes draft (the sample dates were never verified, so nothing becomes
 * official by itself) and inactive becomes cancelled. A duplicate live holiday (same country, area, date and name,
 * ignoring case and surrounding spaces) stops the migration before anything is changed.
 *
 * SQLite only, like the other catalog guards (administrative_areas, identity_document_types): the three states, a
 * sensible name and date, fixed identity, no delete, only the named state moves, a state move changes nothing else, a
 * cancelled holiday is frozen until reopened, and one live holiday per country, area, date and name. SQLite lower()
 * folds ASCII only. The PostgreSQL branch is not written and stays untested until an approved disposable database exists.
 */
return new class extends Migration
{
    private const GUARDS = ['validate_insert', 'validate_update', 'no_delete', 'identity', 'state_moves', 'state_move_only', 'cancelled_frozen'];

    private const NAME_KEY = 'lower(trim(name, char(32, 9, 10, 13, 11)))';

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        $unknown = DB::table('public_holidays')->whereNotIn('status', ['active', 'inactive', 'draft', 'confirmed', 'cancelled'])->count();
        if ($unknown > 0) {
            throw new RuntimeException("public_holidays has {$unknown} rows with an unknown status. Fix them first.");
        }

        DB::transaction(function (): void {
            DB::table('public_holidays')->where('status', 'active')->update(['status' => 'draft']);
            DB::table('public_holidays')->where('status', 'inactive')->update(['status' => 'cancelled']);

            $duplicates = DB::selectOne('SELECT count(*) AS total FROM (SELECT 1 FROM public_holidays WHERE status <> \'cancelled\' GROUP BY country_code, COALESCE(administrative_area_id, 0), holiday_date, '.self::NAME_KEY.' HAVING count(*) > 1)')->total;
            if ($duplicates > 0) {
                throw new RuntimeException("public_holidays has {$duplicates} duplicate live holidays. Fix them first.");
            }

            DB::unprepared('CREATE UNIQUE INDEX public_holidays_live_unique ON public_holidays (country_code, COALESCE(administrative_area_id, 0), holiday_date, '.self::NAME_KEY.") WHERE status <> 'cancelled'");

            $invalid = <<<'SQL'
                NEW.status IS NULL OR NEW.status NOT IN ('draft', 'confirmed', 'cancelled')
                OR NEW.country_code IS NULL OR NEW.country_code NOT GLOB '[A-Z][A-Z]'
                OR NEW.name IS NULL OR typeof(NEW.name) <> 'text'
                OR length(trim(NEW.name, char(32, 9, 10, 13, 11, 160))) NOT BETWEEN 1 AND 180
                OR instr(CAST(NEW.name AS BLOB), x'00') > 0
                OR instr(NEW.name, char(9)) > 0 OR instr(NEW.name, char(10)) > 0 OR instr(NEW.name, char(13)) > 0
                OR NEW.holiday_date IS NULL OR typeof(NEW.holiday_date) <> 'text'
                OR date(NEW.holiday_date) IS NOT NEW.holiday_date
                OR NEW.holiday_date NOT BETWEEN '1900-01-01' AND '2200-12-31'
                SQL;
            foreach (['insert', 'update'] as $event) {
                DB::unprepared("CREATE TRIGGER public_holidays_validate_{$event} BEFORE {$event} ON public_holidays WHEN {$invalid} BEGIN SELECT RAISE(ABORT, 'Invalid public holiday'); END");
            }

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER public_holidays_no_delete BEFORE DELETE ON public_holidays
                BEGIN SELECT RAISE(ABORT, 'Cancel public holidays instead'); END;

                CREATE TRIGGER public_holidays_identity BEFORE UPDATE ON public_holidays
                WHEN OLD.id IS NOT NEW.id OR OLD.country_code IS NOT NEW.country_code
                BEGIN SELECT RAISE(ABORT, 'Public holiday identity is fixed'); END;

                CREATE TRIGGER public_holidays_state_moves BEFORE UPDATE OF status ON public_holidays
                WHEN OLD.status IS NOT NEW.status AND NOT (
                    (OLD.status = 'draft' AND NEW.status IN ('confirmed', 'cancelled'))
                    OR (OLD.status = 'confirmed' AND NEW.status = 'cancelled')
                    OR (OLD.status = 'cancelled' AND NEW.status = 'draft'))
                BEGIN SELECT RAISE(ABORT, 'Invalid public holiday state move'); END;

                CREATE TRIGGER public_holidays_state_move_only BEFORE UPDATE ON public_holidays
                WHEN OLD.status IS NOT NEW.status
                  AND (OLD.name IS NOT NEW.name OR OLD.holiday_date IS NOT NEW.holiday_date OR OLD.administrative_area_id IS NOT NEW.administrative_area_id)
                BEGIN SELECT RAISE(ABORT, 'A state move changes nothing else'); END;

                CREATE TRIGGER public_holidays_cancelled_frozen BEFORE UPDATE ON public_holidays
                WHEN OLD.status = 'cancelled' AND NEW.status = 'cancelled'
                  AND (OLD.name IS NOT NEW.name OR OLD.holiday_date IS NOT NEW.holiday_date OR OLD.administrative_area_id IS NOT NEW.administrative_area_id)
                BEGIN SELECT RAISE(ABORT, 'A cancelled public holiday is frozen until reopened'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (self::GUARDS as $guard) {
            DB::unprepared("DROP TRIGGER IF EXISTS public_holidays_{$guard}");
        }
        DB::unprepared('DROP INDEX IF EXISTS public_holidays_live_unique');
        // Lossy: the three states fold back into the two old ones.
        DB::table('public_holidays')->whereIn('status', ['draft', 'confirmed'])->update(['status' => 'active']);
        DB::table('public_holidays')->where('status', 'cancelled')->update(['status' => 'inactive']);
    }
};
