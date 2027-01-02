<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Medicine ingredients currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE medicine_ingredients (
                medicine_id INTEGER NOT NULL REFERENCES medicines(id) ON DELETE RESTRICT,
                ingredient_id INTEGER NOT NULL REFERENCES ingredients(id) ON DELETE RESTRICT,
                deleted_at DATETIME CHECK (deleted_at IS NULL OR datetime(deleted_at,'+0 seconds') IS deleted_at),
                PRIMARY KEY (medicine_id, ingredient_id)
            ) WITHOUT ROWID;
            CREATE INDEX medicine_ingredients_reverse ON medicine_ingredients(ingredient_id, deleted_at, medicine_id);

            CREATE TRIGGER medicine_ingredients_origin BEFORE INSERT ON medicine_ingredients
            WHEN NEW.deleted_at IS NOT NULL
              OR EXISTS (SELECT 1 FROM medicine_ingredients WHERE medicine_id = NEW.medicine_id AND ingredient_id = NEW.ingredient_id)
              OR NOT EXISTS (SELECT 1 FROM medicines WHERE id = NEW.medicine_id AND is_active = 1 AND deleted_at IS NULL)
              OR NOT EXISTS (SELECT 1 FROM ingredients WHERE id = NEW.ingredient_id AND deleted_at IS NULL)
            BEGIN SELECT RAISE(ABORT, 'Invalid medicine ingredient link'); END;

            CREATE TRIGGER medicine_ingredients_transition BEFORE UPDATE ON medicine_ingredients
            WHEN OLD.medicine_id IS NOT NEW.medicine_id OR OLD.ingredient_id IS NOT NEW.ingredient_id
              OR (OLD.deleted_at IS NULL) = (NEW.deleted_at IS NULL)
              OR (NEW.deleted_at IS NULL AND (
                  NOT EXISTS (SELECT 1 FROM medicines WHERE id = NEW.medicine_id AND is_active = 1 AND deleted_at IS NULL)
                  OR NOT EXISTS (SELECT 1 FROM ingredients WHERE id = NEW.ingredient_id AND deleted_at IS NULL)))
            BEGIN SELECT RAISE(ABORT, 'Invalid medicine ingredient transition'); END;

            CREATE TRIGGER medicine_ingredients_retain BEFORE DELETE ON medicine_ingredients
            BEGIN SELECT RAISE(ABORT, 'Medicine ingredient history is retained'); END;

            CREATE TRIGGER medicines_link_guard BEFORE UPDATE OF deleted_at ON medicines
            WHEN NEW.deleted_at IS NOT NULL AND EXISTS (
                SELECT 1 FROM medicine_ingredients WHERE medicine_id = OLD.id AND deleted_at IS NULL)
            BEGIN SELECT RAISE(ABORT, 'Medicine has current links'); END;

            CREATE TRIGGER ingredients_link_guard BEFORE UPDATE OF deleted_at ON ingredients
            WHEN NEW.deleted_at IS NOT NULL AND EXISTS (
                SELECT 1 FROM medicine_ingredients WHERE ingredient_id = OLD.id AND deleted_at IS NULL)
            BEGIN SELECT RAISE(ABORT, 'Ingredient has current links'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('medicine_ingredients')->exists()) {
            throw new RuntimeException('Medicine ingredient history must be retained.');
        }
        DB::statement('DROP TRIGGER medicines_link_guard');
        DB::statement('DROP TRIGGER ingredients_link_guard');
        Schema::drop('medicine_ingredients');
    }
};
