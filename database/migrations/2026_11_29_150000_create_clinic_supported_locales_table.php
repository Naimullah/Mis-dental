<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $references = DB::table('clinics')->select('id as clinic_id', 'default_locale_code as locale_code')
            ->union(DB::table('clinic_branches')->whereNotNull('default_locale_code')->select('clinic_id', 'default_locale_code as locale_code'));

        if (DB::query()->fromSub(clone $references, 'configured')
            ->join('locales', 'locales.code', '=', 'configured.locale_code')->where('locales.is_active', false)->exists()) {
            throw new RuntimeException('Resolve inactive clinic or branch default locales before migrating clinic supported locales.');
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $booleans = $sqlite ? 'CHECK (is_enabled IN (0, 1)), CHECK (is_default IN (0, 1)),' : '';
        DB::statement(<<<SQL
            CREATE TABLE clinic_supported_locales (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                is_enabled BOOLEAN NOT NULL,
                is_default BOOLEAN NOT NULL,
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                {$booleans}
                CHECK (NOT is_default OR is_enabled),
                PRIMARY KEY (clinic_id, locale_code)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX clinic_supported_locales_one_default ON clinic_supported_locales (clinic_id) WHERE is_default');
        DB::statement('CREATE INDEX clinic_supported_locales_locale_idx ON clinic_supported_locales (locale_code)');
        DB::table('clinic_supported_locales')->insertUsing(['clinic_id', 'locale_code', 'is_enabled', 'is_default'],
            DB::query()->fromSub($references, 'configured')->join('clinics', 'clinics.id', '=', 'configured.clinic_id')
                ->select('configured.clinic_id', 'configured.locale_code')
                ->selectRaw('TRUE, configured.locale_code = clinics.default_locale_code')
        );

        $sync = <<<'SQL'
            UPDATE clinic_supported_locales SET is_default = FALSE
                WHERE clinic_id = NEW.id AND is_default AND locale_code <> NEW.default_locale_code;
            INSERT INTO clinic_supported_locales (clinic_id, locale_code, is_enabled, is_default)
                VALUES (NEW.id, NEW.default_locale_code, TRUE, TRUE)
                ON CONFLICT (clinic_id, locale_code) DO UPDATE SET is_enabled = TRUE, is_default = TRUE;
            SQL;
        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER clinic_locale_membership_insert AFTER INSERT ON clinics BEGIN {$sync} END");
            DB::unprepared("CREATE TRIGGER clinic_locale_membership_update AFTER UPDATE OF default_locale_code ON clinics
                WHEN OLD.default_locale_code <> NEW.default_locale_code BEGIN {$sync} END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION sync_clinic_locale_membership() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                {$sync}
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER clinic_locale_membership_insert AFTER INSERT ON clinics
                FOR EACH ROW EXECUTE FUNCTION sync_clinic_locale_membership();
            CREATE TRIGGER clinic_locale_membership_update AFTER UPDATE OF default_locale_code ON clinics
                FOR EACH ROW WHEN (OLD.default_locale_code IS DISTINCT FROM NEW.default_locale_code)
                EXECUTE FUNCTION sync_clinic_locale_membership();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER clinic_locale_membership_insert');
            DB::statement('DROP TRIGGER clinic_locale_membership_update');
        } else {
            DB::statement('DROP TRIGGER clinic_locale_membership_insert ON clinics');
            DB::statement('DROP TRIGGER clinic_locale_membership_update ON clinics');
            DB::statement('DROP FUNCTION sync_clinic_locale_membership()');
        }

        Schema::dropIfExists('clinic_supported_locales');
    }
};
