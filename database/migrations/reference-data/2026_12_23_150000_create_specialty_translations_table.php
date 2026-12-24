<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE specialty_translations (
                specialty_id BIGINT NOT NULL REFERENCES specialties (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(140) NOT NULL CHECK (length(trim(display_name)) BETWEEN 1 AND 140),
                description TEXT NULL,
                PRIMARY KEY (specialty_id, locale_code)
            )
            SQL);
        DB::statement('CREATE INDEX specialty_translations_locale_idx ON specialty_translations (locale_code, specialty_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('specialty_translations');
    }
};
