<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        DB::statement(<<<SQL
            CREATE TABLE clinic_ui_translation_overrides (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                translation_key VARCHAR(160) NOT NULL CHECK (length(trim(translation_key)) BETWEEN 1 AND 160),
                message_text TEXT NOT NULL CHECK (length(trim(message_text)) BETWEEN 1 AND 1000),
                review_status VARCHAR(20) NOT NULL,
                reviewed_by_user_id BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                updated_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (clinic_id, locale_code, translation_key),
                CHECK ((review_status = 'pending' AND reviewed_by_user_id IS NULL)
                    OR (review_status IN ('approved', 'rejected') AND reviewed_by_user_id IS NOT NULL))
            )
            SQL);
        DB::statement('CREATE INDEX clinic_ui_overrides_status_idx ON clinic_ui_translation_overrides (clinic_id, review_status, id)');
        DB::statement('CREATE INDEX clinic_ui_overrides_reviewer_idx ON clinic_ui_translation_overrides (reviewed_by_user_id)');
        DB::statement('CREATE INDEX clinic_ui_overrides_locale_idx ON clinic_ui_translation_overrides (locale_code)');
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_ui_translation_overrides');
    }
};
