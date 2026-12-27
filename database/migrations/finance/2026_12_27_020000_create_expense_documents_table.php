<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        // Let the database create the private token. It never appears in query bindings.
        $key = $sqlite ? 'lower(hex(randomblob(16)))' : "replace(gen_random_uuid()::text, '-', '')";
        $format = $sqlite ? "length(storage_key) = 32 AND storage_key NOT GLOB '*[^0-9a-f]*'" : "storage_key ~ '^[0-9a-f]{32}$'";

        DB::statement(<<<SQL
            CREATE TABLE expense_documents (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                expense_id BIGINT NOT NULL,
                document_type VARCHAR(40) NOT NULL CHECK (document_type IN ('receipt','invoice','contract','other')),
                storage_key VARCHAR(500) NOT NULL DEFAULT ({$key}) UNIQUE CHECK ({$format}),
                uploaded_by BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                created_at TIMESTAMPTZ NOT NULL,
                deleted_at TIMESTAMPTZ,
                FOREIGN KEY (clinic_id, expense_id) REFERENCES expenses(clinic_id,id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX expense_documents_listing ON expense_documents(clinic_id,expense_id,deleted_at,created_at,id)');
        DB::statement('CREATE INDEX expense_documents_expense ON expense_documents(expense_id)');
        DB::statement('CREATE INDEX expense_documents_uploader ON expense_documents(uploaded_by)');

        $invalid = 'NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id OR NEW.expense_id <> OLD.expense_id
            OR NEW.storage_key <> OLD.storage_key OR NEW.created_at <> OLD.created_at OR NEW.uploaded_by <> OLD.uploaded_by
            OR (NEW.document_type <> OLD.document_type AND (OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL))';
        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER expense_documents_guard BEFORE UPDATE ON expense_documents WHEN {$invalid}
                BEGIN SELECT RAISE(ABORT, 'Invalid document change'); END");
            DB::unprepared("CREATE TRIGGER expense_documents_no_delete BEFORE DELETE ON expense_documents
                BEGIN SELECT RAISE(ABORT, 'Archive documents instead'); END");
            DB::unprepared("CREATE TRIGGER expense_documents_no_replace BEFORE INSERT ON expense_documents
                WHEN EXISTS (SELECT 1 FROM expense_documents WHERE id = NEW.id OR storage_key = NEW.storage_key)
                BEGIN SELECT RAISE(ABORT, 'Cannot replace a document'); END");
        } else {
            DB::unprepared("CREATE FUNCTION guard_expense_documents() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP = 'DELETE' OR ({$invalid}) THEN
                        RAISE EXCEPTION 'Invalid document change' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                \$\$;
                CREATE TRIGGER expense_documents_guard BEFORE UPDATE OR DELETE ON expense_documents
                    FOR EACH ROW EXECUTE FUNCTION guard_expense_documents();");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_documents');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_expense_documents()');
        }
    }
};
