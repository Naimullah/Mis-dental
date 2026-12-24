<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        // SQLite REPLACE can bypass delete triggers when recursive triggers are off.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER tax_registrations_no_replace BEFORE INSERT ON legal_entity_tax_registrations
            WHEN EXISTS (SELECT 1 FROM legal_entity_tax_registrations WHERE id = NEW.id)
            BEGIN
                SELECT RAISE(ABORT, 'Tax registration history cannot be replaced');
            END
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS tax_registrations_no_replace');
        }
    }
};
