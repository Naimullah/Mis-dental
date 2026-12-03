<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** P05.04 internal announcements and P05.05 their translations. Posts are never deleted. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $restrict = 'ON UPDATE RESTRICT ON DELETE RESTRICT';

        DB::statement(<<<SQL
            CREATE TABLE announcement_posts (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) {$restrict},
                branch_id BIGINT NULL,
                title VARCHAR(200) NOT NULL CHECK (length(trim(title)) > 0 AND length(title) <= 200),
                body TEXT NOT NULL CHECK (length(trim(body)) > 0 AND length(body) <= 10000),
                published_at TIMESTAMP NULL,
                expires_at TIMESTAMP NULL,
                created_by BIGINT NOT NULL REFERENCES users (id) {$restrict},
                status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'archived')),
                CHECK (status <> 'published' OR published_at IS NOT NULL),
                CHECK (expires_at IS NULL OR published_at IS NULL OR expires_at > published_at),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) {$restrict}
            )
            SQL);
        DB::statement('CREATE INDEX announcement_posts_feed_idx ON announcement_posts (clinic_id, status, published_at)');
        DB::statement('CREATE INDEX announcement_posts_branch_idx ON announcement_posts (clinic_id, branch_id)');
        DB::statement('CREATE INDEX announcement_posts_creator_idx ON announcement_posts (created_by)');

        DB::statement(<<<SQL
            CREATE TABLE announcement_translations (
                clinic_id BIGINT NOT NULL,
                announcement_id BIGINT NOT NULL,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) {$restrict},
                title VARCHAR(200) NOT NULL CHECK (length(trim(title)) > 0 AND length(title) <= 200),
                body TEXT NOT NULL CHECK (length(trim(body)) > 0 AND length(body) <= 10000),
                PRIMARY KEY (announcement_id, locale_code),
                FOREIGN KEY (clinic_id, announcement_id) REFERENCES announcement_posts (clinic_id, id) {$restrict}
            )
            SQL);
        DB::statement('CREATE INDEX announcement_translations_clinic_idx ON announcement_translations (clinic_id, announcement_id)');
        DB::statement('CREATE INDEX announcement_translations_locale_idx ON announcement_translations (locale_code)');

        $guards = [
            ['announcement_posts_identity', 'announcement_posts', 'UPDATE', 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.created_by <> NEW.created_by', 'An announcement cannot change clinic or creator'],
            ['announcement_posts_no_delete', 'announcement_posts', 'DELETE', null, 'Announcements are archived, not deleted'],
            ['announcement_translations_identity', 'announcement_translations', 'UPDATE', 'OLD.clinic_id <> NEW.clinic_id OR OLD.announcement_id <> NEW.announcement_id OR OLD.locale_code <> NEW.locale_code', 'A translation cannot move'],
        ];
        foreach ($guards as [$name, $table, $operation, $when, $message]) {
            if ($sqlite) {
                $condition = $when === null ? '' : "WHEN {$when}";
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON {$table} {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END");

                continue;
            }

            $test = $when ?? 'TRUE';
            DB::unprepared(<<<SQL
                CREATE FUNCTION guard_{$name}() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF {$test} THEN RAISE EXCEPTION '{$message}' USING ERRCODE = '23514'; END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER {$name} BEFORE {$operation} ON {$table} FOR EACH ROW EXECUTE FUNCTION guard_{$name}();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_translations');
        Schema::dropIfExists('announcement_posts');
        if (DB::getDriverName() === 'pgsql') {
            foreach (['announcement_posts_identity', 'announcement_posts_no_delete', 'announcement_translations_identity'] as $name) {
                DB::statement("DROP FUNCTION guard_{$name}()");
            }
        }
    }
};
