<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Procedure teeth: which teeth of the shared catalog a session procedure covers (a filling on one tooth, a bridge over
 * three). A pure link table keyed by procedure and tooth, with the clinic as tenant key (a link can only join a procedure
 * of its own clinic) and the user and time that linked it. A tooth appears once per procedure. The links are draft data
 * only while the procedure is planned and its session is planned or in progress: only then can one be added or removed.
 * Once the procedure is performed, signed or voided, or the session is signed or cancelled, the links are frozen and
 * never deleted (protected clinical evidence). A link is never edited (remove and add instead) and teeth are never
 * deleted from the catalog. Rules that need the acting user, the patient's state or the audit trail live in the service.
 * Times are UTC text `Y-m-d H:i:s`. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Procedure teeth currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $open = static fn (string $ref): string => 'EXISTS (SELECT 1 FROM session_procedures p JOIN treatment_sessions s ON s.clinic_id = p.clinic_id AND s.id = p.session_id'
            ." WHERE p.clinic_id = {$ref}.clinic_id AND p.id = {$ref}.procedure_id AND p.status = 'planned' AND s.status IN ('planned', 'in_progress'))";

        DB::unprepared(<<<SQL
            CREATE TABLE procedure_teeth (
                procedure_id INTEGER NOT NULL,
                tooth_id INTEGER NOT NULL REFERENCES teeth(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                PRIMARY KEY (procedure_id, tooth_id),
                FOREIGN KEY (clinic_id, procedure_id) REFERENCES session_procedures(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            );
            CREATE INDEX procedure_teeth_tooth ON procedure_teeth (tooth_id);
            CREATE INDEX procedure_teeth_clinic_procedure ON procedure_teeth (clinic_id, procedure_id);
            CREATE INDEX procedure_teeth_created_by ON procedure_teeth (created_by);

            CREATE TRIGGER procedure_teeth_insert BEFORE INSERT ON procedure_teeth
            WHEN NOT {$open('NEW')}
            BEGIN SELECT RAISE(ABORT, 'Teeth are set only on a planned procedure of a planned or in-progress session'); END;

            CREATE TRIGGER procedure_teeth_no_update BEFORE UPDATE ON procedure_teeth
            BEGIN SELECT RAISE(ABORT, 'A procedure tooth link is never edited; remove it and add another'); END;

            CREATE TRIGGER procedure_teeth_delete BEFORE DELETE ON procedure_teeth
            WHEN NOT {$open('OLD')}
            BEGIN SELECT RAISE(ABORT, 'Teeth of a performed, signed or voided procedure are protected'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('procedure_teeth')->exists()) {
            throw new RuntimeException('Cannot drop retained procedure teeth.');
        }

        Schema::drop('procedure_teeth');
    }
};
