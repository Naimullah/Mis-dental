<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Announcement translation upgrade requires SQLite.');
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TABLE announcement_translations_next (
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    announcement_id BIGINT NOT NULL,
                    locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT
                        CHECK(length(locale_code) BETWEEN 1 AND 20),
                    title VARCHAR(200) NOT NULL CHECK(length(trim(title,char(9,10,13,32))) > 0 AND length(title) <= 200 AND instr(title,char(0)) = 0),
                    body TEXT NOT NULL CHECK(length(trim(body,char(9,10,13,32))) > 0 AND length(body) <= 10000 AND instr(body,char(0)) = 0),
                    deleted_at DATETIME CHECK(deleted_at IS NULL OR datetime(deleted_at) IS NOT NULL),
                    PRIMARY KEY(announcement_id,locale_code),
                    FOREIGN KEY(clinic_id,announcement_id) REFERENCES announcement_posts(clinic_id,id) ON UPDATE RESTRICT ON DELETE RESTRICT
                );
                INSERT INTO announcement_translations_next
                    SELECT clinic_id,announcement_id,locale_code,title,body,deleted_at FROM announcement_translations;
                SQL);
            if (DB::select('PRAGMA foreign_key_check(announcement_translations_next)')
                || DB::table('announcement_translations')->count() !== DB::table('announcement_translations_next')->count()
                || DB::selectOne('SELECT clinic_id,announcement_id,locale_code,title,body,deleted_at FROM announcement_translations
                    EXCEPT SELECT * FROM announcement_translations_next LIMIT 1')) {
                throw new RuntimeException('Translation copy did not preserve all original rows.');
            }
            DB::unprepared(<<<'SQL'
                DROP TABLE announcement_translations;
                ALTER TABLE announcement_translations_next RENAME TO announcement_translations;
                CREATE INDEX announcement_translations_clinic_idx ON announcement_translations(clinic_id,announcement_id);
                CREATE INDEX announcement_translations_locale_idx ON announcement_translations(locale_code);
                CREATE TRIGGER announcement_translations_identity BEFORE UPDATE ON announcement_translations
                WHEN OLD.clinic_id IS NOT NEW.clinic_id OR OLD.announcement_id IS NOT NEW.announcement_id
                    OR OLD.locale_code IS NOT NEW.locale_code
                    OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                    OR (OLD.deleted_at IS NOT NEW.deleted_at AND (OLD.title IS NOT NEW.title OR OLD.body IS NOT NEW.body))
                    OR EXISTS(SELECT 1 FROM announcement_posts WHERE clinic_id=OLD.clinic_id AND id=OLD.announcement_id AND status='archived')
                BEGIN SELECT RAISE(ABORT,'Protected announcement translation'); END;
                CREATE TRIGGER announcement_translations_insert BEFORE INSERT ON announcement_translations
                WHEN NEW.deleted_at IS NOT NULL
                    OR EXISTS(SELECT 1 FROM announcement_translations WHERE announcement_id=NEW.announcement_id AND locale_code=NEW.locale_code)
                    OR EXISTS(SELECT 1 FROM announcement_posts WHERE clinic_id=NEW.clinic_id AND id=NEW.announcement_id AND status='archived')
                BEGIN SELECT RAISE(ABORT,'Duplicate or protected announcement translation'); END;
                CREATE TRIGGER announcement_translations_retain BEFORE DELETE ON announcement_translations
                BEGIN SELECT RAISE(ABORT,'Retain announcement translations'); END;
                SQL);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only migration. Preserve retained announcement translations.');
    }
};
