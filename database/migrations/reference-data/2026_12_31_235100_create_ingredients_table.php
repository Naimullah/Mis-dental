<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('The ingredient catalog currently requires SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE ingredients (
                id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                name VARCHAR(180) COLLATE NOCASE NOT NULL UNIQUE CHECK (
                    length(name) BETWEEN 1 AND 180 AND instr(name,char(0)) = 0
                    AND name = trim(name,char(9,10,11,12,13,32,160))),
                deleted_at DATETIME CHECK (deleted_at IS NULL OR datetime(deleted_at,'+0 seconds') IS deleted_at)
            );
            CREATE INDEX ingredients_listing ON ingredients(deleted_at,name,id);

            CREATE TRIGGER ingredients_origin BEFORE INSERT ON ingredients
            WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM ingredients WHERE id = NEW.id OR name = NEW.name)
            BEGIN SELECT RAISE(ABORT, 'Ingredient name already reserved'); END;

            CREATE TRIGGER ingredients_retain BEFORE DELETE ON ingredients
            BEGIN SELECT RAISE(ABORT, 'Ingredients are retained'); END;

            CREATE TRIGGER ingredients_changes BEFORE UPDATE ON ingredients
            WHEN NEW.id IS NOT OLD.id
                OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                OR (NEW.deleted_at IS NOT OLD.deleted_at AND NEW.name COLLATE BINARY IS NOT OLD.name)
                OR EXISTS (SELECT 1 FROM ingredients WHERE name = NEW.name AND id <> OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Invalid ingredient change'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('ingredients')->exists()) {
            throw new RuntimeException('Ingredient history must be retained.');
        }
        Schema::dropIfExists('ingredients');
    }
};
