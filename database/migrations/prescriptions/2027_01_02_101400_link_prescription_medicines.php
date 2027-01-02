<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Keep existing free text and issued documents exactly as recorded.
        DB::statement('ALTER TABLE prescription_items ADD COLUMN medicine_id BIGINT NULL REFERENCES medicines(id) ON DELETE RESTRICT');
        DB::statement('CREATE INDEX prescription_items_medicine ON prescription_items(medicine_id)');
        if (DB::getDriverName() === 'sqlite') {
            foreach (['insert' => 'INSERT', 'update' => 'UPDATE OF medicine_id, medicine_name_snapshot'] as $name => $event) {
                DB::statement("CREATE TRIGGER prescription_medicine_$name BEFORE $event ON prescription_items
                    WHEN NEW.medicine_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM medicines
                        WHERE id=NEW.medicine_id AND generic_name=NEW.medicine_name_snapshot AND is_active=1 AND deleted_at IS NULL)
                    BEGIN SELECT RAISE(ABORT,'Invalid catalog selection'); END");
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Preserve prescription catalog links.');
    }
};
