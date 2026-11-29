<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER branch_addresses_require_branch_country BEFORE INSERT ON branch_addresses
                WHEN NOT EXISTS (
                    SELECT 1 FROM clinic_branches WHERE id = NEW.branch_id
                        AND clinic_id = NEW.clinic_id AND country_iso2 IS NOT NULL
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Branch address requires a branch country');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER clinic_branches_preserve_address_country BEFORE UPDATE OF country_iso2 ON clinic_branches
                WHEN OLD.country_iso2 IS NOT NEW.country_iso2 AND EXISTS (
                    SELECT 1 FROM branch_addresses WHERE branch_id = OLD.id AND clinic_id = OLD.clinic_id
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Branch country cannot change while addresses exist');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION t0202_require_branch_country() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM 1 FROM clinic_branches WHERE id = NEW.branch_id
                    AND clinic_id = NEW.clinic_id AND country_iso2 IS NOT NULL FOR SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Branch address requires a branch country' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION t0202_preserve_address_country() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.country_iso2 IS DISTINCT FROM NEW.country_iso2 AND EXISTS (
                    SELECT 1 FROM branch_addresses WHERE branch_id = OLD.id AND clinic_id = OLD.clinic_id
                ) THEN
                    RAISE EXCEPTION 'Branch country cannot change while addresses exist' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER branch_addresses_require_branch_country BEFORE INSERT ON branch_addresses FOR EACH ROW EXECUTE FUNCTION t0202_require_branch_country()');
        DB::statement('CREATE TRIGGER clinic_branches_preserve_address_country BEFORE UPDATE OF country_iso2 ON clinic_branches FOR EACH ROW EXECUTE FUNCTION t0202_preserve_address_country()');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER clinic_branches_preserve_address_country');
            DB::statement('DROP TRIGGER branch_addresses_require_branch_country');

            return;
        }

        DB::statement('DROP TRIGGER clinic_branches_preserve_address_country ON clinic_branches');
        DB::statement('DROP TRIGGER branch_addresses_require_branch_country ON branch_addresses');
        DB::statement('DROP FUNCTION t0202_preserve_address_country()');
        DB::statement('DROP FUNCTION t0202_require_branch_country()');
    }
};
