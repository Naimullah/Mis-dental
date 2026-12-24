<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 118: extends the document_templates stub used by branch settings. name, code and timestamps stay. A row
 * inserted with only clinic, name and code (the older writers) is completed by the database: the type from the
 * code, the clinic's default language and the name as title. A template is deactivated, never deleted, and never
 * moves to another clinic or branch.
 */
return new class extends Migration
{
    private const TYPES = "'invoice', 'receipt', 'credit_note', 'refund', 'payment', 'quotation', 'prescription'";

    private const PAPER = "'A4', 'A5', 'LETTER', 'THERMAL_80', 'THERMAL_58'";

    private const DIGITS = "'latn', 'arab', 'arabext'";

    private const TYPE_FROM_CODE = "CASE upper(replace(code, '-', '_')) WHEN 'PRESCRIPTION' THEN 'prescription' WHEN 'INVOICE' THEN 'invoice' ELSE 'receipt' END";

    public function up(): void
    {
        Schema::table('document_templates', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_type', 40)->default('');
            $table->string('locale_code', 20)->default('');
            $table->string('title', 180)->default('');
            $table->string('paper_size', 12)->default('A4');
            $table->text('header_text')->nullable();
            $table->text('footer_text')->nullable();
            $table->boolean('show_logo')->default(false);
            $table->smallInteger('version_no')->default(1);
            $table->string('numbering_system_code', 32)->nullable();
            $table->index(['clinic_id', 'branch_id', 'locale_code'], 'document_templates_scope_idx');
        });
        DB::statement('UPDATE document_templates SET document_type = '.self::TYPE_FROM_CODE.',
            locale_code = (SELECT default_locale_code FROM clinics WHERE clinics.id = document_templates.clinic_id),
            title = name');

        DB::getDriverName() === 'sqlite' ? $this->sqliteGuards() : $this->postgresGuards();
    }

    private function sqliteGuards(): void
    {
        DB::unprepared("CREATE TRIGGER document_templates_complete AFTER INSERT ON document_templates
            WHEN NEW.document_type = '' OR NEW.locale_code = '' OR NEW.title = ''
            BEGIN
                UPDATE document_templates SET
                    document_type = CASE WHEN document_type = '' THEN ".self::TYPE_FROM_CODE." ELSE document_type END,
                    locale_code = CASE WHEN locale_code = '' THEN (SELECT default_locale_code FROM clinics WHERE clinics.id = document_templates.clinic_id) ELSE locale_code END,
                    title = CASE WHEN title = '' THEN name ELSE title END
                WHERE id = NEW.id;
            END");

        foreach (['insert' => true, 'update' => false] as $event => $inserting) {
            // On insert an empty value means "complete it for me"; on update it is never allowed.
            $empty = $inserting ? "NEW.document_type <> '' AND " : '';
            $emptyLocale = $inserting ? "NEW.locale_code <> '' AND " : '';
            $title = $inserting ? 'length(NEW.title) > 180' : 'length(trim(NEW.title)) = 0 OR length(NEW.title) > 180';
            DB::unprepared("CREATE TRIGGER document_templates_values_{$event} BEFORE ".strtoupper($event)." ON document_templates
                WHEN ({$empty}NEW.document_type NOT IN (".self::TYPES."))
                    OR ({$emptyLocale}NOT EXISTS (SELECT 1 FROM locales WHERE code = NEW.locale_code))
                    OR {$title}
                    OR NEW.paper_size NOT IN (".self::PAPER.')
                    OR (NEW.numbering_system_code IS NOT NULL AND NEW.numbering_system_code NOT IN ('.self::DIGITS."))
                    OR NEW.show_logo NOT IN (0, 1) OR NEW.version_no < 1 OR NEW.version_no > 32767
                    OR (NEW.branch_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM clinic_branches WHERE id = NEW.branch_id AND clinic_id = NEW.clinic_id))
                BEGIN SELECT RAISE(ABORT, 'Invalid document template'); END");
        }
        DB::unprepared("CREATE TRIGGER document_templates_identity BEFORE UPDATE ON document_templates
            WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.branch_id IS NOT OLD.branch_id
            BEGIN SELECT RAISE(ABORT, 'A document template keeps its clinic and branch'); END");
        DB::unprepared("CREATE TRIGGER document_templates_no_delete BEFORE DELETE ON document_templates
            BEGIN SELECT RAISE(ABORT, 'Document templates are deactivated, not deleted'); END");
    }

    private function postgresGuards(): void
    {
        DB::statement('ALTER TABLE document_templates
            ADD CONSTRAINT document_templates_locale_fk FOREIGN KEY (locale_code) REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT document_templates_branch_fk FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT document_templates_type_check CHECK (document_type IN ('.self::TYPES.')),
            ADD CONSTRAINT document_templates_title_check CHECK (length(trim(title)) BETWEEN 1 AND 180),
            ADD CONSTRAINT document_templates_paper_check CHECK (paper_size IN ('.self::PAPER.')),
            ADD CONSTRAINT document_templates_digits_check CHECK (numbering_system_code IS NULL OR numbering_system_code IN ('.self::DIGITS.')),
            ADD CONSTRAINT document_templates_version_check CHECK (version_no >= 1)');
        DB::unprepared("CREATE FUNCTION guard_document_templates() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Document templates are deactivated, not deleted' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.document_type = '' THEN
                        NEW.document_type := CASE upper(replace(NEW.code, '-', '_')) WHEN 'PRESCRIPTION' THEN 'prescription' WHEN 'INVOICE' THEN 'invoice' ELSE 'receipt' END;
                    END IF;
                    IF NEW.locale_code = '' THEN
                        SELECT default_locale_code INTO NEW.locale_code FROM clinics WHERE id = NEW.clinic_id;
                    END IF;
                    IF NEW.title = '' THEN NEW.title := NEW.name; END IF;
                ELSIF NEW.id IS DISTINCT FROM OLD.id OR NEW.clinic_id IS DISTINCT FROM OLD.clinic_id OR NEW.branch_id IS DISTINCT FROM OLD.branch_id THEN
                    RAISE EXCEPTION 'A document template keeps its clinic and branch' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER document_templates_guard BEFORE INSERT OR UPDATE OR DELETE ON document_templates
                FOR EACH ROW EXECUTE FUNCTION guard_document_templates();");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['complete', 'values_insert', 'values_update', 'identity', 'no_delete'] as $trigger) {
                DB::statement("DROP TRIGGER IF EXISTS document_templates_{$trigger}");
            }
        } else {
            DB::statement('DROP TRIGGER IF EXISTS document_templates_guard ON document_templates');
            DB::statement('DROP FUNCTION IF EXISTS guard_document_templates()');
        }

        Schema::table('document_templates', function (Blueprint $table): void {
            $table->dropIndex('document_templates_scope_idx');
            $table->dropColumn(['branch_id', 'document_type', 'locale_code', 'title', 'paper_size', 'header_text', 'footer_text', 'show_logo', 'version_no', 'numbering_system_code']);
        });
    }
};
