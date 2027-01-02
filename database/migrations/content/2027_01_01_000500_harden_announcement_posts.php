<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Announcement migration currently requires SQLite.');
        }

        DB::transaction(function (): void {
            if (DB::table('announcement_posts')->whereRaw('length(title) > 180')->exists()) {
                throw new RuntimeException('Resolve announcement titles longer than 180 characters before migration.');
            }
            $deferred = (int) DB::scalar('PRAGMA defer_foreign_keys');
            $translations = DB::table('announcement_translations')->count();
            // Keep the child table and its FK untouched while replacing its parent by the same name.
            DB::statement('PRAGMA defer_foreign_keys = ON');
            DB::unprepared(<<<'SQL'
                CREATE TEMP TABLE post_snapshot_195 AS SELECT * FROM announcement_posts;
                DROP TABLE announcement_posts;
                CREATE TABLE announcement_posts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id > 0),
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    branch_id BIGINT,
                    title VARCHAR(180) NOT NULL CHECK(length(trim(title,char(9,10,13,32))) > 0 AND length(title) <= 180 AND instr(title,char(0)) = 0),
                    body TEXT NOT NULL CHECK(length(trim(body,char(9,10,13,32))) > 0 AND length(body) <= 10000 AND instr(body,char(0)) = 0),
                    published_at DATETIME CHECK(published_at IS NULL OR datetime(published_at) IS NOT NULL),
                    expires_at DATETIME CHECK(expires_at IS NULL OR datetime(expires_at) IS NOT NULL),
                    created_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','published','archived')),
                    CHECK(status <> 'draft' OR published_at IS NULL),
                    CHECK(status <> 'published' OR published_at IS NOT NULL),
                    CHECK(expires_at IS NULL OR published_at IS NULL OR julianday(expires_at) > julianday(published_at)),
                    UNIQUE(clinic_id,id),
                    FOREIGN KEY(clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id) ON UPDATE RESTRICT ON DELETE RESTRICT
                );
                INSERT INTO announcement_posts SELECT * FROM post_snapshot_195;
                CREATE INDEX announcement_posts_feed_idx ON announcement_posts(clinic_id,status,published_at);
                CREATE INDEX announcement_posts_branch_idx ON announcement_posts(clinic_id,branch_id);
                CREATE INDEX announcement_posts_creator_idx ON announcement_posts(created_by);
                CREATE TRIGGER announcement_posts_no_delete BEFORE DELETE ON announcement_posts
                BEGIN SELECT RAISE(ABORT,'Retain announcement history'); END;
                CREATE TRIGGER announcement_posts_no_replace BEFORE INSERT ON announcement_posts
                WHEN NEW.status <> 'draft' OR EXISTS(SELECT 1 FROM announcement_posts WHERE id=NEW.id)
                BEGIN SELECT RAISE(ABORT,'Create a new draft'); END;
                CREATE TRIGGER announcement_posts_identity BEFORE UPDATE ON announcement_posts
                WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.created_by IS NOT OLD.created_by
                    OR OLD.status = 'archived'
                    OR (OLD.status = 'published' AND (NEW.status = 'draft' OR NEW.branch_id IS NOT OLD.branch_id
                        OR NEW.published_at IS NOT OLD.published_at))
                    OR (OLD.status <> NEW.status AND (NEW.branch_id IS NOT OLD.branch_id OR NEW.title IS NOT OLD.title
                        OR NEW.body IS NOT OLD.body OR NEW.expires_at IS NOT OLD.expires_at
                        OR (NEW.status='archived' AND NEW.published_at IS NOT OLD.published_at)))
                BEGIN SELECT RAISE(ABORT,'Invalid announcement change'); END;
                SQL);
            if (DB::selectOne('SELECT * FROM post_snapshot_195 EXCEPT SELECT * FROM announcement_posts LIMIT 1')
                || DB::table('post_snapshot_195')->count() !== DB::table('announcement_posts')->count()
                || $translations !== DB::table('announcement_translations')->count()
                || DB::select('PRAGMA foreign_key_check(announcement_translations)')
                || DB::select('PRAGMA foreign_key_check(announcement_posts)')) {
                throw new RuntimeException('Announcement migration verification failed.');
            }
            DB::statement('DROP TABLE temp.post_snapshot_195');
            if (! $deferred) {
                DB::statement('PRAGMA defer_foreign_keys = OFF');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only migration. Preserve announcement history and translations.');
    }
};
