<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('The medicine catalog currently requires SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE medicines (
                id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                code VARCHAR(40) NOT NULL UNIQUE CHECK (length(code) BETWEEN 1 AND 40 AND instr(code,char(0)) = 0
                    AND code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9._-]*'),
                generic_name VARCHAR(180) NOT NULL CHECK (length(generic_name) BETWEEN 1 AND 180
                    AND instr(generic_name,char(0)) = 0 AND generic_name = trim(generic_name,char(9,10,11,12,13,32,160))),
                is_active BOOLEAN NOT NULL CHECK (is_active IN (0,1)),
                deleted_at DATETIME CHECK (deleted_at IS NULL OR (is_active = 0 AND datetime(deleted_at,'+0 seconds') IS deleted_at))
            );
            CREATE INDEX medicines_listing ON medicines(deleted_at,is_active,generic_name,id);

            CREATE TRIGGER medicines_origin BEFORE INSERT ON medicines
            WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM medicines WHERE id = NEW.id OR code = NEW.code)
            BEGIN SELECT RAISE(ABORT, 'Medicine identity already reserved'); END;

            CREATE TRIGGER medicines_retention BEFORE DELETE ON medicines
            BEGIN SELECT RAISE(ABORT, 'Medicines are retained'); END;

            CREATE TRIGGER medicines_changes BEFORE UPDATE ON medicines
            WHEN NEW.id IS NOT OLD.id OR NEW.code IS NOT OLD.code
              OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
              OR (NEW.deleted_at IS NOT OLD.deleted_at AND
                 (OLD.is_active OR NEW.is_active OR NEW.generic_name IS NOT OLD.generic_name))
            BEGIN SELECT RAISE(ABORT, 'Invalid medicine change'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('medicines')->exists()) {
            throw new RuntimeException('Medicine codes must be retained.');
        }
        Schema::dropIfExists('medicines');
    }
};
