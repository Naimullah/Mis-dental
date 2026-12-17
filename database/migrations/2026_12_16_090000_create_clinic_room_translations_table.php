<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE clinic_room_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                room_id BIGINT NOT NULL REFERENCES clinic_rooms(id) ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON DELETE RESTRICT
                    CHECK(length(locale_code) BETWEEN 1 AND 20),
                display_name VARCHAR(160) NOT NULL CHECK(
                    typeof(display_name) = 'text' AND length(display_name) BETWEEN 1 AND 160
                    AND trim(display_name, char(9,10,13,32)) <> '' AND instr(display_name,char(0)) = 0),
                created_at DATETIME, updated_at DATETIME, deleted_at DATETIME,
                PRIMARY KEY(room_id, locale_code),
                FOREIGN KEY(clinic_id, room_id) REFERENCES clinic_rooms(clinic_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX room_translation_clinic ON clinic_room_translations(clinic_id, room_id);
            CREATE INDEX room_translation_locale ON clinic_room_translations(locale_code);
            CREATE TRIGGER room_translation_identity BEFORE UPDATE ON clinic_room_translations
            WHEN OLD.clinic_id IS NOT NEW.clinic_id OR OLD.room_id IS NOT NEW.room_id
                OR OLD.locale_code IS NOT NEW.locale_code OR OLD.created_at IS NOT NEW.created_at
                OR (OLD.deleted_at IS NOT NULL AND NEW.display_name IS NOT OLD.display_name)
            BEGIN SELECT RAISE(ABORT, 'Protected room translation'); END;
            CREATE TRIGGER room_translation_insert BEFORE INSERT ON clinic_room_translations
            WHEN EXISTS(SELECT 1 FROM clinic_room_translations WHERE room_id=NEW.room_id AND locale_code=NEW.locale_code)
            BEGIN SELECT RAISE(ABORT, 'Duplicate room translation'); END;
            CREATE TRIGGER room_translation_retain BEFORE DELETE ON clinic_room_translations
            BEGIN SELECT RAISE(ABORT, 'Room translations are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('clinic_room_translations')->exists()) {
            throw new RuntimeException('Cannot drop retained room translations.');
        }
        Schema::drop('clinic_room_translations');
    }
};
