<?php

use Database\Seeders\ToothNumberingSystemTranslationSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tooth_numbering_system_translations', function (Blueprint $table): void {
            $table->string('numbering_system_code', 32);
            $table->string('locale_code', 20);
            $table->string('display_name', 120);
            $table->primary(['numbering_system_code', 'locale_code'], 'tooth_numbering_translations_pk');
            $table->foreign('numbering_system_code', 'tooth_numbering_translations_system_fk')
                ->references('code')->on('tooth_numbering_systems')->restrictOnUpdate()->restrictOnDelete();
            $table->foreign('locale_code', 'tooth_numbering_translations_locale_fk')
                ->references('code')->on('locales')->restrictOnUpdate()->restrictOnDelete();
            $table->index('locale_code', 'tooth_numbering_translations_locale_idx');
        });

        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER tooth_numbering_translations_name_{$event} BEFORE {$event} ON tooth_numbering_system_translations
                    WHEN length(trim(NEW.display_name)) = 0 OR length(NEW.display_name) > 120
                    BEGIN
                        SELECT RAISE(ABORT, 'Invalid numbering system translation name');
                    END
                    SQL);
            }
        } else {
            DB::statement('ALTER TABLE tooth_numbering_system_translations ADD CONSTRAINT tooth_numbering_translations_name_check CHECK (length(trim(display_name)) > 0)');
        }

        (new ToothNumberingSystemTranslationSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('tooth_numbering_system_translations');
    }
};
