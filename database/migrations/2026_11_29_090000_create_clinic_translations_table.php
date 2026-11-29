<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE clinic_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(160) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 160),
                public_description TEXT NULL CHECK (length(public_description) <= 4000),
                PRIMARY KEY (clinic_id, locale_code)
            )
            SQL);
        DB::statement('CREATE INDEX clinic_translations_locale_idx ON clinic_translations (locale_code)');
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_translations');
    }
};
