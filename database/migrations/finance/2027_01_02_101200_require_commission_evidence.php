<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doctor_compensation_contracts', function (Blueprint $table): void {
            // No backfill. Approval alone is not evidence that a signature was verified.
            $table->string('signed_reference', 120)->nullable();
            $table->date('signed_on')->nullable();
        });

        $invalid = "NEW.procedure_id IS NULL OR NOT EXISTS (
            SELECT 1 FROM doctor_compensation_contracts c WHERE c.clinic_id=NEW.clinic_id
            AND c.id=NEW.contract_id AND length(trim(c.signed_reference))>0 AND c.signed_on<=NEW.accrued_on
            AND c.approved_by IS NOT NULL AND c.status='approved')";
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER commission_evidence BEFORE INSERT ON doctor_commission_entries
                WHEN $invalid BEGIN SELECT RAISE(ABORT, 'Commission requires signed evidence'); END");
        } else {
            DB::statement("CREATE FUNCTION check_commission_evidence() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN IF $invalid THEN RAISE EXCEPTION 'Commission requires signed evidence'; END IF; RETURN NEW; END; $$");
            DB::statement('CREATE TRIGGER commission_evidence BEFORE INSERT ON doctor_commission_entries
                FOR EACH ROW EXECUTE FUNCTION check_commission_evidence()');
        }
    }

    public function down(): void
    {
        throw new LogicException('Preserve signed contract references. Use a forward migration.');
    }
};
