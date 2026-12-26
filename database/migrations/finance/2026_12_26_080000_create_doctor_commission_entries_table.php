<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        if (! $sqlite && DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Commission entries require SQLite or PostgreSQL.');
        }
        DB::statement('CREATE UNIQUE INDEX commission_contract_parent ON doctor_compensation_contracts (clinic_id, id)');
        DB::statement('CREATE UNIQUE INDEX commission_allocation_parent ON payment_allocations (clinic_id, id)');
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (typeof(basis_amount) IN ('integer','real') AND round(basis_amount,4)=basis_amount
            AND typeof(earned_amount) IN ('integer','real') AND round(earned_amount,4)=earned_amount
            AND typeof(rate_percent) IN ('integer','real') AND round(rate_percent,5)=rate_percent
            AND date(accrued_on,'+0 days') IS accrued_on)," : '';
        DB::statement(<<<SQL
            CREATE TABLE doctor_commission_entries (
                id $id,
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                dentist_id BIGINT NOT NULL,
                contract_id BIGINT NOT NULL,
                procedure_id BIGINT NULL,
                payment_allocation_id BIGINT NOT NULL,
                branch_id BIGINT NOT NULL,
                basis_amount NUMERIC(19,4) NOT NULL CHECK (basis_amount > 0 AND basis_amount < 1000000000000000),
                rate_percent NUMERIC(9,5) NOT NULL CHECK (rate_percent BETWEEN 0 AND 100),
                earned_amount NUMERIC(19,4) NOT NULL CHECK (earned_amount >= 0 AND earned_amount < 1000000000000000),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL CHECK (status IN ('accrued','approved','paid','reversed')),
                accrued_on DATE NOT NULL,
                $checks
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, contract_id) REFERENCES doctor_compensation_contracts(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, procedure_id) REFERENCES session_procedures(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, payment_allocation_id) REFERENCES payment_allocations(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['dentist_id', 'contract_id', 'procedure_id', 'payment_allocation_id', 'branch_id', 'currency_code'] as $column) {
            DB::statement("CREATE INDEX commission_$column ON doctor_commission_entries ($column)");
        }
        DB::statement('CREATE INDEX commission_branch_history ON doctor_commission_entries (clinic_id, branch_id, accrued_on, id)');
        // There is no approved split on an allocation. This also covers a NULL procedure.
        DB::statement("CREATE UNIQUE INDEX commission_live_allocation ON doctor_commission_entries (clinic_id, payment_allocation_id) WHERE status <> 'reversed'");

        $this->guard('retain', 'DELETE', 'TRUE');
        $this->guard('source', 'INSERT', <<<'SQL'
            NEW.status <> 'accrued' OR NOT EXISTS (
                SELECT 1 FROM payment_allocations a
                JOIN invoices i ON i.clinic_id=a.clinic_id AND i.id=a.invoice_id
                JOIN patient_payments p ON p.clinic_id=a.clinic_id AND p.id=a.payment_id
                JOIN doctor_compensation_contracts c ON c.clinic_id=a.clinic_id AND c.id=NEW.contract_id
                JOIN clinic_branches b ON b.clinic_id=a.clinic_id AND b.id=i.branch_id
                WHERE a.clinic_id=NEW.clinic_id AND a.id=NEW.payment_allocation_id
                AND i.branch_id=NEW.branch_id AND p.collected_at_branch_id=i.branch_id AND p.patient_id=i.patient_id
                AND p.status='posted' AND i.status IN ('issued','partly_paid','paid')
                AND a.currency_code=NEW.currency_code AND i.currency_code=a.currency_code AND p.currency_code=a.currency_code
                AND b.legal_entity_id=i.legal_entity_id AND c.legal_entity_id=i.legal_entity_id AND c.currency_code=a.currency_code
                AND c.dentist_id=NEW.dentist_id AND c.status='approved' AND c.commission_percent=NEW.rate_percent
                AND c.effective_from<=NEW.accrued_on AND (c.effective_to IS NULL OR c.effective_to>=NEW.accrued_on)
                AND ((NEW.procedure_id IS NULL AND c.commission_basis<>'service_fee' AND NOT EXISTS (
                    SELECT 1 FROM invoice_items l WHERE l.clinic_id=i.clinic_id AND l.invoice_id=i.id AND l.procedure_id IS NOT NULL))
                    OR (EXISTS (SELECT 1 FROM invoice_items l
                        JOIN session_procedures sp ON sp.clinic_id=l.clinic_id AND sp.id=l.procedure_id
                        JOIN treatment_sessions s ON s.clinic_id=sp.clinic_id AND s.id=sp.session_id
                        WHERE l.clinic_id=i.clinic_id AND l.invoice_id=i.id AND sp.id=NEW.procedure_id
                        AND sp.status='signed' AND sp.currency_code=i.currency_code AND s.dentist_id=c.dentist_id
                        AND s.branch_id=i.branch_id AND s.patient_id=i.patient_id)
                    AND (SELECT count(*) FROM invoice_items l WHERE l.clinic_id=i.clinic_id AND l.invoice_id=i.id)=1))
            )
            SQL);
        if ($sqlite) {
            $this->guard('replace', 'INSERT', "EXISTS (SELECT 1 FROM doctor_commission_entries WHERE id=NEW.id OR
                (clinic_id=NEW.clinic_id AND payment_allocation_id=NEW.payment_allocation_id AND status<>'reversed'))");
        }
        $fixed = ['id', 'clinic_id', 'dentist_id', 'contract_id', 'procedure_id', 'payment_allocation_id', 'branch_id',
            'basis_amount', 'rate_percent', 'earned_amount', 'currency_code', 'accrued_on'];
        $this->guard('workflow', 'UPDATE', $this->changed($fixed)." OR NOT (
            (OLD.status='accrued' AND NEW.status IN ('approved','reversed')) OR
            (OLD.status='approved' AND NEW.status IN ('paid','reversed')) OR
            (OLD.status='paid' AND NEW.status='reversed'))");

        foreach (['INSERT', 'UPDATE'] as $op) {
            $this->guard('period_'.strtolower($op), $op, <<<'SQL'
                (SELECT count(*) FROM accounting_periods ap JOIN doctor_compensation_contracts c
                    ON c.clinic_id=ap.clinic_id AND c.legal_entity_id=ap.legal_entity_id
                    WHERE c.clinic_id=NEW.clinic_id AND c.id=NEW.contract_id AND ap.deleted_at IS NULL
                    AND ap.starts_on<=NEW.accrued_on AND (ap.ends_on IS NULL OR ap.ends_on>=NEW.accrued_on))<>1
                OR NOT EXISTS (SELECT 1 FROM accounting_periods ap JOIN doctor_compensation_contracts c
                    ON c.clinic_id=ap.clinic_id AND c.legal_entity_id=ap.legal_entity_id
                    WHERE c.clinic_id=NEW.clinic_id AND c.id=NEW.contract_id AND ap.deleted_at IS NULL AND ap.status='open'
                    AND ap.starts_on<=NEW.accrued_on AND (ap.ends_on IS NULL OR ap.ends_on>=NEW.accrued_on))
                SQL);
        }
        $this->guard('allocation', 'UPDATE', "NEW.applied_amount<>OLD.applied_amount AND EXISTS (
            SELECT 1 FROM doctor_commission_entries e WHERE e.clinic_id=OLD.clinic_id
            AND e.payment_allocation_id=OLD.id AND e.status<>'reversed')", 'payment_allocations');
        $this->guard('contract', 'UPDATE', '('.$this->changed(['dentist_id', 'legal_entity_id', 'currency_code', 'commission_basis', 'commission_percent']).')
            AND EXISTS (SELECT 1 FROM doctor_commission_entries e WHERE e.clinic_id=OLD.clinic_id AND e.contract_id=OLD.id)', 'doctor_compensation_contracts');
    }

    /**
     * @param  list<literal-string>  $fields
     * @return literal-string
     */
    private function changed(array $fields): string
    {
        $operator = DB::getDriverName() === 'sqlite' ? 'IS NOT' : 'IS DISTINCT FROM';

        return implode(' OR ', array_map(fn ($field) => "OLD.$field $operator NEW.$field", $fields));
    }

    /**
     * @param  literal-string  $name
     * @param  literal-string  $event
     * @param  literal-string  $condition
     * @param  literal-string  $table
     */
    private function guard(string $name, string $event, string $condition, string $table = 'doctor_commission_entries'): void
    {
        $name = 'commission_'.$name;
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER $name BEFORE $event ON $table WHEN $condition
                BEGIN SELECT RAISE(ABORT, '$name'); END");
        } else {
            DB::unprepared("CREATE FUNCTION {$name}_guard() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN IF $condition THEN RAISE EXCEPTION '$name' USING ERRCODE='23514'; END IF; RETURN NEW; END; $$;
                CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW EXECUTE FUNCTION {$name}_guard()");
        }
    }

    public function down(): void
    {
        foreach (['allocation' => 'payment_allocations', 'contract' => 'doctor_compensation_contracts'] as $name => $table) {
            $on = DB::getDriverName() === 'pgsql' ? " ON $table" : '';
            DB::statement("DROP TRIGGER IF EXISTS commission_$name$on");
        }
        Schema::dropIfExists('doctor_commission_entries');
        if (DB::getDriverName() === 'pgsql') {
            foreach (['retain', 'source', 'workflow', 'period_insert', 'period_update', 'allocation', 'contract'] as $name) {
                DB::statement("DROP FUNCTION IF EXISTS commission_{$name}_guard()");
            }
        }
        DB::statement('DROP INDEX IF EXISTS commission_contract_parent');
        DB::statement('DROP INDEX IF EXISTS commission_allocation_parent');
    }
};
