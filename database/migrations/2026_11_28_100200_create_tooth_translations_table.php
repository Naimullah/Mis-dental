<?php

use Database\Seeders\ToothTranslationSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tooth_translations', function (Blueprint $table): void {
            $table->foreignId('tooth_id')->constrained('teeth')->restrictOnUpdate()->restrictOnDelete();
            $table->string('locale_code', 20);
            $table->string('display_name', 120);
            $table->primary(['tooth_id', 'locale_code']);
            $table->foreign('locale_code')->references('code')->on('locales')->restrictOnUpdate()->restrictOnDelete();
            $table->index('locale_code');
        });

        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER tooth_translations_name_check_{$event} BEFORE {$event} ON tooth_translations
                    WHEN length(trim(NEW.display_name)) = 0 OR length(NEW.display_name) > 120
                    BEGIN
                        SELECT RAISE(ABORT, 'Invalid tooth translation name');
                    END
                    SQL);
            }
        } else {
            DB::statement('ALTER TABLE tooth_translations ADD CONSTRAINT tooth_translations_name_check CHECK (length(trim(display_name)) > 0)');
        }

        (new ToothTranslationSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('tooth_translations');
    }
};
