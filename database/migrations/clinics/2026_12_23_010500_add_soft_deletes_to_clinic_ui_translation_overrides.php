<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'clinic_ui_translation_overrides';

    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->softDeletesTz();
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER clinic_ui_overrides_prevent_delete
                BEFORE DELETE ON clinic_ui_translation_overrides
                BEGIN
                    SELECT RAISE(ABORT, 'Clinic translations must be archived.');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION prevent_clinic_ui_override_delete() RETURNS trigger AS $body$
            BEGIN
                RAISE EXCEPTION 'Clinic translations must be archived.';
            END;
            $body$ LANGUAGE plpgsql
            SQL);
        DB::statement('CREATE TRIGGER clinic_ui_overrides_prevent_delete BEFORE DELETE ON clinic_ui_translation_overrides FOR EACH ROW EXECUTE FUNCTION prevent_clinic_ui_override_delete()');
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Rolling back would make archived translations visible again.');
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER clinic_ui_overrides_prevent_delete');
        } else {
            DB::statement('DROP TRIGGER clinic_ui_overrides_prevent_delete ON clinic_ui_translation_overrides');
            DB::statement('DROP FUNCTION prevent_clinic_ui_override_delete()');
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });
    }
};
