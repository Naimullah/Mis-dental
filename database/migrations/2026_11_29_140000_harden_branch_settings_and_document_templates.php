<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep the accepted calendar set fixed for migration replay.
        $calendars = "'buddhist', 'chinese', 'coptic', 'dangi', 'ethioaa', 'ethiopic', 'gregory', 'hebrew', 'indian', 'islamic', 'islamic-civil', 'islamic-rgsa', 'islamic-tbla', 'islamic-umalqura', 'iso8601', 'japanese', 'persian', 'roc'";
        $valid = 'invoice_due_days BETWEEN 0 AND 365 OR invoice_due_days IS NULL';
        $calendar = "local_calendar_code IN ({$calendars}) OR local_calendar_code IS NULL";
        if (DB::table('branch_settings')->whereRaw("NOT ({$valid}) OR NOT ({$calendar})")->exists()) {
            throw new RuntimeException('Correct out-of-range invoice days or unsupported calendar codes before migrating branch settings.');
        }

        Schema::table('document_templates', function (Blueprint $table): void {
            $table->string('code', 64)->default('');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        DB::table('document_templates')->update([
            'code' => DB::raw("'legacy-' || id"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Schema::table('document_templates', function (Blueprint $table): void {
            $table->unique(['clinic_id', 'code']);
        });

        if (DB::getDriverName() === 'sqlite') {
            foreach (['insert', 'update'] as $event) {
                DB::unprepared("CREATE TRIGGER document_templates_code_{$event} BEFORE {$event} ON document_templates
                    WHEN length(trim(NEW.code)) NOT BETWEEN 1 AND 64
                    BEGIN SELECT RAISE(ABORT, 'Invalid document template code'); END");
                DB::unprepared("CREATE TRIGGER branch_settings_values_{$event} BEFORE {$event} ON branch_settings
                    WHEN NEW.invoice_due_days > 365 OR NEW.local_calendar_code NOT IN ({$calendars})
                    BEGIN SELECT RAISE(ABORT, 'Invalid branch settings value'); END");
            }

            return;
        }

        DB::statement('ALTER TABLE document_templates ADD CONSTRAINT document_templates_code_check CHECK (length(trim(code)) BETWEEN 1 AND 64)');
        DB::statement("ALTER TABLE branch_settings
            ADD CONSTRAINT branch_settings_invoice_days_check CHECK ({$valid}),
            ADD CONSTRAINT branch_settings_calendar_check CHECK ({$calendar})");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER document_templates_code_insert; DROP TRIGGER document_templates_code_update;');
            DB::unprepared('DROP TRIGGER branch_settings_values_insert; DROP TRIGGER branch_settings_values_update;');
        } else {
            DB::statement('ALTER TABLE document_templates DROP CONSTRAINT document_templates_code_check');
            DB::statement('ALTER TABLE branch_settings DROP CONSTRAINT branch_settings_invoice_days_check, DROP CONSTRAINT branch_settings_calendar_check');
        }

        Schema::table('document_templates', function (Blueprint $table): void {
            $table->dropUnique(['clinic_id', 'code']);
        });
        Schema::table('document_templates', function (Blueprint $table): void {
            $table->dropColumn(['code', 'is_active', 'created_at', 'updated_at']);
        });
    }
};
