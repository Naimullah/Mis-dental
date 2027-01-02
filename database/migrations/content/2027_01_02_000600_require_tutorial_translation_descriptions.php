<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Tutorial translation validation currently requires SQLite.');
        }

        // Preserve historical rows until their text is edited.
        foreach (['insert' => 'INSERT', 'edit' => 'UPDATE OF title, description'] as $name => $operation) {
            DB::statement(<<<SQL
                CREATE TRIGGER tutorial_description_{$name} BEFORE {$operation} ON tutorial_step_translations
                WHEN typeof(NEW.description) <> 'text'
                  OR length(trim(NEW.description, char(9,10,11,12,13,32,133,160,5760,8192,8193,8194,8195,
                      8196,8197,8198,8199,8200,8201,8202,8232,8233,8239,8287,12288))) = 0
                BEGIN SELECT RAISE(ABORT,'Tutorial description required'); END
                SQL);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS tutorial_description_edit');
        DB::statement('DROP TRIGGER IF EXISTS tutorial_description_insert');
    }
};
