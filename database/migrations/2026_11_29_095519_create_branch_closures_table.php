<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        match ($driver) {
            'sqlite' => $this->createSqliteTable(),
            'pgsql' => $this->createPostgresTable(),
            default => throw new RuntimeException(
                "Unsupported database driver: {$driver}"
            ),
        };
    }

    private function createSqliteTable(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE branch_closures (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                clinic_id INTEGER NOT NULL,
                branch_id INTEGER NOT NULL,
                starts_at DATETIME NOT NULL,
                ends_at DATETIME NOT NULL,
                reason VARCHAR(500) NOT NULL,
                created_by INTEGER NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

                CONSTRAINT branch_closures_clinic_fk
                    FOREIGN KEY (clinic_id)
                    REFERENCES clinics (id)
                    ON DELETE RESTRICT
                    ON UPDATE RESTRICT,

                CONSTRAINT branch_closures_branch_fk
                    FOREIGN KEY (clinic_id, branch_id)
                    REFERENCES clinic_branches (clinic_id, id)
                    ON DELETE RESTRICT
                    ON UPDATE RESTRICT,

                CONSTRAINT branch_closures_creator_fk
                    FOREIGN KEY (created_by)
                    REFERENCES users (id)
                    ON DELETE RESTRICT
                    ON UPDATE RESTRICT,

                CONSTRAINT branch_closures_period_check
                    CHECK (ends_at > starts_at),

                CONSTRAINT branch_closures_reason_check
                    CHECK (
                        length(trim(reason, char(9, 10, 11, 12, 13, 32)))
                            BETWEEN 1 AND 500
                        AND length(reason) <= 500
                    ),

                CONSTRAINT branch_closures_start_format_check
                    CHECK (
                        strftime(
                            '%Y-%m-%d %H:%M:%S',
                            starts_at,
                            '+0 seconds'
                        ) IS starts_at
                    ),

                CONSTRAINT branch_closures_end_format_check
                    CHECK (
                        strftime(
                            '%Y-%m-%d %H:%M:%S',
                            ends_at,
                            '+0 seconds'
                        ) IS ends_at
                    ),

                CONSTRAINT branch_closures_created_format_check
                    CHECK (
                        strftime(
                            '%Y-%m-%d %H:%M:%S',
                            created_at,
                            '+0 seconds'
                        ) IS created_at
                    )
            )
            SQL);

        $this->createIndexes();
        $this->createSqliteTriggers();
    }

    private function createPostgresTable(): void
    {
        Schema::create('branch_closures', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('branch_id');

            $table->timestamp('starts_at', 0);
            $table->timestamp('ends_at', 0);

            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by');

            $table->timestamp('created_at', 0)
                ->default(DB::raw("(CURRENT_TIMESTAMP AT TIME ZONE 'UTC')"));

            $table->foreign(
                'clinic_id',
                'branch_closures_clinic_fk'
            )
                ->references('id')
                ->on('clinics')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->foreign(
                ['clinic_id', 'branch_id'],
                'branch_closures_branch_fk'
            )
                ->references(['clinic_id', 'id'])
                ->on('clinic_branches')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->foreign(
                'created_by',
                'branch_closures_creator_fk'
            )
                ->references('id')
                ->on('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE branch_closures
            ADD CONSTRAINT branch_closures_period_check
            CHECK (
                isfinite(starts_at)
                AND isfinite(ends_at)
                AND ends_at > starts_at
            )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE branch_closures
            ADD CONSTRAINT branch_closures_reason_check
            CHECK (
                reason ~ '[^[:space:]]'
                AND char_length(reason) <= 500
            )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE branch_closures
            ADD CONSTRAINT branch_closures_created_check
            CHECK (isfinite(created_at))
            SQL);

        $this->createIndexes();

        /*
         * PostgreSQL exclusion constraint:
         * Prevent overlapping closures for the same branch,
         * including concurrent transactions.
         *
         * [) means inclusive start and exclusive end.
         * Built-in range types avoid requiring btree_gist.
         */
        DB::statement(<<<'SQL'
            ALTER TABLE branch_closures
            ADD CONSTRAINT branch_closures_no_overlap
            EXCLUDE USING gist (
                (int8range(branch_id, branch_id, '[]')) WITH &&,
                (tsrange(starts_at, ends_at, '[)')) WITH &&
            )
            SQL);

        $this->createPostgresTriggers();
    }

    private function createIndexes(): void
    {
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX branch_closures_period_unique
            ON branch_closures (
                clinic_id,
                branch_id,
                starts_at,
                ends_at
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX branch_closures_start_index
            ON branch_closures (
                clinic_id,
                branch_id,
                starts_at
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX branch_closures_end_index
            ON branch_closures (
                clinic_id,
                branch_id,
                ends_at
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX branch_closures_creator_index
            ON branch_closures (created_by)
            SQL);
    }

    private function createSqliteTriggers(): void
    {
        /*
         * Reject overlapping closures and protect existing
         * identifiers against INSERT OR REPLACE.
         */
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branch_closures_insert_guard
            BEFORE INSERT ON branch_closures
            FOR EACH ROW
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Existing branch closure identity cannot be replaced.'
                )
                WHERE EXISTS (
                    SELECT 1
                    FROM branch_closures AS existing
                    WHERE existing.id = NEW.id
                );

                SELECT RAISE(
                    ABORT,
                    'Branch closure overlaps an existing closure.'
                )
                WHERE EXISTS (
                    SELECT 1
                    FROM branch_closures AS existing
                    WHERE existing.clinic_id = NEW.clinic_id
                      AND existing.branch_id = NEW.branch_id
                      AND NEW.starts_at < existing.ends_at
                      AND NEW.ends_at > existing.starts_at
                );
            END
            SQL);

        /*
         * Identity, ownership and creator are immutable.
         * Started and completed closures cannot be edited.
         */
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branch_closures_update_guard
            BEFORE UPDATE ON branch_closures
            FOR EACH ROW
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Branch closure identity is immutable.'
                )
                WHERE NEW.id IS NOT OLD.id
                   OR NEW.clinic_id IS NOT OLD.clinic_id
                   OR NEW.branch_id IS NOT OLD.branch_id
                   OR NEW.created_by IS NOT OLD.created_by
                   OR NEW.created_at IS NOT OLD.created_at;

                SELECT RAISE(
                    ABORT,
                    'Started or completed closures cannot be modified.'
                )
                WHERE (
                    OLD.starts_at <= CURRENT_TIMESTAMP
                    OR NEW.starts_at <= CURRENT_TIMESTAMP
                )
                AND (
                    NEW.starts_at IS NOT OLD.starts_at
                    OR NEW.ends_at IS NOT OLD.ends_at
                    OR NEW.reason IS NOT OLD.reason
                );

                SELECT RAISE(
                    ABORT,
                    'Branch closure overlaps an existing closure.'
                )
                WHERE EXISTS (
                    SELECT 1
                    FROM branch_closures AS existing
                    WHERE existing.id <> OLD.id
                      AND existing.clinic_id = NEW.clinic_id
                      AND existing.branch_id = NEW.branch_id
                      AND NEW.starts_at < existing.ends_at
                      AND NEW.ends_at > existing.starts_at
                );
            END
            SQL);

        /*
         * Preserve all closure records.
         */
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branch_closures_delete_guard
            BEFORE DELETE ON branch_closures
            FOR EACH ROW
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Physical deletion of branch closures is prohibited.'
                );
            END
            SQL);
    }

    private function createPostgresTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION branch_closures_guard_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_OP IN ('DELETE', 'TRUNCATE') THEN
                    RAISE EXCEPTION
                        'Physical deletion of branch closures is prohibited.'
                        USING ERRCODE = '23514';
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.clinic_id IS DISTINCT FROM OLD.clinic_id
                    OR NEW.branch_id IS DISTINCT FROM OLD.branch_id
                    OR NEW.created_by IS DISTINCT FROM OLD.created_by
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION
                        'Branch closure identity is immutable.'
                        USING ERRCODE = '23514';
                END IF;

                IF (
                    OLD.starts_at <= (
                        clock_timestamp() AT TIME ZONE 'UTC'
                    )
                    OR NEW.starts_at <= (
                        clock_timestamp() AT TIME ZONE 'UTC'
                    )
                ) AND (
                    NEW.starts_at IS DISTINCT FROM OLD.starts_at
                    OR NEW.ends_at IS DISTINCT FROM OLD.ends_at
                    OR NEW.reason IS DISTINCT FROM OLD.reason
                )
                THEN
                    RAISE EXCEPTION
                        'Started or completed closures cannot be modified.'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branch_closures_update_guard
            BEFORE UPDATE ON branch_closures
            FOR EACH ROW
            EXECUTE FUNCTION branch_closures_guard_fn()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branch_closures_delete_guard
            BEFORE DELETE ON branch_closures
            FOR EACH ROW
            EXECUTE FUNCTION branch_closures_guard_fn()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branch_closures_truncate_guard
            BEFORE TRUNCATE ON branch_closures
            FOR EACH STATEMENT
            EXECUTE FUNCTION branch_closures_guard_fn()
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_closures');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'DROP FUNCTION IF EXISTS branch_closures_guard_fn()'
            );
        }
    }
};
