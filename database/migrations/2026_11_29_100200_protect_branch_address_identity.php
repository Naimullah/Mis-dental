<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * T02.02 — Branch address identity protection.
     *
     * Once created, the following fields are immutable:
     *
     * - id
     * - clinic_id
     * - branch_id
     * - created_at
     *
     * Enforced for both Eloquent and direct SQL writes.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER branch_addresses_identity_immutable
                BEFORE UPDATE ON branch_addresses
                WHEN
                    OLD.id IS NOT NEW.id
                    OR OLD.clinic_id IS NOT NEW.clinic_id
                    OR OLD.branch_id IS NOT NEW.branch_id
                    OR OLD.created_at IS NOT NEW.created_at
                BEGIN
                    SELECT RAISE(
                        ABORT,
                        'Branch address identity is immutable'
                    );
                END
                SQL);

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION t0202_protect_address_identity()
                RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    IF
                        OLD.id IS DISTINCT FROM NEW.id
                        OR OLD.clinic_id IS DISTINCT FROM NEW.clinic_id
                        OR OLD.branch_id IS DISTINCT FROM NEW.branch_id
                        OR OLD.created_at IS DISTINCT FROM NEW.created_at
                    THEN
                        RAISE EXCEPTION
                            'Branch address identity is immutable'
                            USING ERRCODE = '23514';
                    END IF;

                    RETURN NEW;
                END;
                $$
                SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER branch_addresses_identity_immutable
                BEFORE UPDATE ON branch_addresses
                FOR EACH ROW
                EXECUTE FUNCTION t0202_protect_address_identity()
                SQL);

            return;
        }

        throw new RuntimeException(
            'Unsupported database driver for T02.02.'
        );
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement(
                'DROP TRIGGER IF EXISTS branch_addresses_identity_immutable'
            );

            return;
        }

        if ($driver === 'pgsql') {
            DB::statement(
                'DROP TRIGGER IF EXISTS branch_addresses_identity_immutable
                 ON branch_addresses'
            );

            DB::statement(
                'DROP FUNCTION IF EXISTS t0202_protect_address_identity()'
            );

            return;
        }

        throw new RuntimeException(
            'Unsupported database driver for T02.02.'
        );
    }
};
