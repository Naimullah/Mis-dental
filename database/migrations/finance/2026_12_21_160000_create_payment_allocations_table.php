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
            throw new RuntimeException('Unsupported allocation database.');
        }

        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite
            ? "CHECK (typeof(applied_amount) IN ('integer','real') AND round(applied_amount,4) = applied_amount AND datetime(applied_at) IS NOT NULL),"
            : '';
        DB::statement(<<<SQL
            CREATE TABLE payment_allocations (
                id $id,
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                payment_id BIGINT NOT NULL,
                invoice_id BIGINT NOT NULL,
                applied_amount NUMERIC(19,4) NOT NULL CHECK (applied_amount > 0 AND applied_amount < 1000000000000000),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON DELETE RESTRICT,
                applied_at TIMESTAMPTZ NOT NULL,
                $checks
                FOREIGN KEY (clinic_id, payment_id) REFERENCES patient_payments(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'payment_id', 'invoice_id', 'currency_code'] as $column) {
            DB::statement("CREATE INDEX payment_allocations_$column ON payment_allocations ($column)");
        }
        if ($sqlite) {
            $this->sqliteGuards();
        } else {
            $this->postgresGuards();
        }
    }

    private function sqliteGuards(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER allocations_protect_delete BEFORE DELETE ON payment_allocations
            BEGIN SELECT RAISE(ABORT, 'Retain allocations'); END;
            CREATE TRIGGER allocations_protect_replace BEFORE INSERT ON payment_allocations
            WHEN EXISTS (SELECT 1 FROM payment_allocations WHERE id = NEW.id)
            BEGIN SELECT RAISE(ABORT, 'Retain allocations'); END;
            CREATE TRIGGER allocations_identity BEFORE UPDATE ON payment_allocations
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
              OR OLD.payment_id IS NOT NEW.payment_id OR OLD.invoice_id IS NOT NEW.invoice_id
              OR OLD.currency_code IS NOT NEW.currency_code OR OLD.applied_at IS NOT NEW.applied_at
            BEGIN SELECT RAISE(ABORT, 'Allocation identity is fixed'); END;
            CREATE TRIGGER allocations_payment BEFORE UPDATE OF status ON patient_payments
            WHEN NEW.status = 'reversed' AND EXISTS (
                SELECT 1 FROM payment_allocations WHERE clinic_id = OLD.clinic_id AND payment_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Payment has allocations'); END;
            CREATE TRIGGER allocations_invoice BEFORE UPDATE OF status ON invoices
            WHEN NEW.status = 'void' AND EXISTS (
                SELECT 1 FROM payment_allocations WHERE clinic_id = OLD.clinic_id AND invoice_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Invoice has allocations'); END;
            SQL);

        // Sum scaled units instead of binary fractions. The service also checks exact decimal totals.
        foreach (['INSERT', 'UPDATE'] as $operation) {
            $exclude = $operation === 'UPDATE' ? 'AND a.id <> OLD.id' : '';
            $statuses = $operation === 'UPDATE' ? "'issued','partly_paid','paid'" : "'issued','partly_paid'";
            DB::unprepared(<<<SQL
                CREATE TRIGGER allocations_validate_$operation BEFORE $operation ON payment_allocations
                WHEN NOT EXISTS (
                    SELECT 1 FROM patient_payments p
                    JOIN invoices i ON i.clinic_id = p.clinic_id AND i.patient_id = p.patient_id
                        AND i.branch_id = p.collected_at_branch_id AND i.currency_code = p.currency_code
                    JOIN currencies c ON c.code = p.currency_code
                    WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payment_id AND i.id = NEW.invoice_id
                      AND p.status = 'posted' AND i.status IN ($statuses)
                      AND c.code = NEW.currency_code AND c.minor_units BETWEEN 0 AND 4
                      AND round(NEW.applied_amount, c.minor_units) = NEW.applied_amount
                      AND round(NEW.applied_amount * 10000) + (
                          SELECT total(round(a.applied_amount * 10000)) FROM payment_allocations a
                          WHERE a.clinic_id = NEW.clinic_id AND a.payment_id = NEW.payment_id $exclude
                      ) <= round(p.amount * 10000)
                      AND round(NEW.applied_amount * 10000) + (
                          SELECT total(round(a.applied_amount * 10000)) FROM payment_allocations a
                          WHERE a.clinic_id = NEW.clinic_id AND a.invoice_id = NEW.invoice_id $exclude
                      ) <= round(i.grand_total_snapshot * 10000)
                )
                BEGIN SELECT RAISE(ABORT, 'Invalid allocation'); END;
                SQL);
        }
    }

    private function postgresGuards(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_payment_allocation() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                p patient_payments%ROWTYPE;
                i invoices%ROWTYPE;
            BEGIN
                IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND
                    (OLD.id, OLD.clinic_id, OLD.payment_id, OLD.invoice_id, OLD.currency_code, OLD.applied_at)
                    IS DISTINCT FROM
                    (NEW.id, NEW.clinic_id, NEW.payment_id, NEW.invoice_id, NEW.currency_code, NEW.applied_at)) THEN
                    RAISE EXCEPTION 'Retain allocation identity';
                END IF;
                SELECT * INTO STRICT p FROM patient_payments WHERE clinic_id = NEW.clinic_id AND id = NEW.payment_id FOR UPDATE;
                SELECT * INTO STRICT i FROM invoices WHERE clinic_id = NEW.clinic_id AND id = NEW.invoice_id FOR UPDATE;
                IF p.status <> 'posted' OR (i.status NOT IN ('issued','partly_paid') AND NOT (TG_OP = 'UPDATE' AND i.status = 'paid'))
                    OR p.patient_id <> i.patient_id OR p.collected_at_branch_id <> i.branch_id
                    OR NEW.currency_code <> p.currency_code OR NEW.currency_code <> i.currency_code
                    OR NOT EXISTS (SELECT 1 FROM currencies WHERE code = NEW.currency_code
                        AND minor_units BETWEEN 0 AND 4 AND round(NEW.applied_amount, minor_units) = NEW.applied_amount)
                    OR NEW.applied_amount + (SELECT coalesce(sum(applied_amount),0) FROM payment_allocations
                        WHERE clinic_id = NEW.clinic_id AND payment_id = p.id AND id <> NEW.id) > p.amount
                    OR NEW.applied_amount + (SELECT coalesce(sum(applied_amount),0) FROM payment_allocations
                        WHERE clinic_id = NEW.clinic_id AND invoice_id = i.id AND id <> NEW.id) > i.grand_total_snapshot THEN
                    RAISE EXCEPTION 'Invalid allocation';
                END IF;
                RETURN NEW;
            END; $$;
            CREATE TRIGGER allocations_guard BEFORE INSERT OR UPDATE OR DELETE ON payment_allocations
                FOR EACH ROW EXECUTE FUNCTION guard_payment_allocation();

            CREATE FUNCTION guard_allocated_parent() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (TG_TABLE_NAME = 'patient_payments' AND NEW.status = 'reversed' AND EXISTS (
                    SELECT 1 FROM payment_allocations WHERE clinic_id = OLD.clinic_id AND payment_id = OLD.id))
                OR (TG_TABLE_NAME = 'invoices' AND NEW.status = 'void' AND EXISTS (
                    SELECT 1 FROM payment_allocations WHERE clinic_id = OLD.clinic_id AND invoice_id = OLD.id)) THEN
                    RAISE EXCEPTION 'Active allocations';
                END IF;
                RETURN NEW;
            END; $$;
            CREATE TRIGGER allocations_payment BEFORE UPDATE OF status ON patient_payments
                FOR EACH ROW EXECUTE FUNCTION guard_allocated_parent();
            CREATE TRIGGER allocations_invoice BEFORE UPDATE OF status ON invoices
                FOR EACH ROW EXECUTE FUNCTION guard_allocated_parent();
            SQL);
    }

    public function down(): void
    {
        if (DB::table('payment_allocations')->exists()) {
            throw new RuntimeException('Retain payment allocations.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER allocations_payment ON patient_payments');
            DB::statement('DROP TRIGGER allocations_invoice ON invoices');
            DB::statement('DROP FUNCTION guard_allocated_parent()');
            Schema::drop('payment_allocations');
            DB::statement('DROP FUNCTION guard_payment_allocation()');
        } else {
            DB::statement('DROP TRIGGER allocations_payment');
            DB::statement('DROP TRIGGER allocations_invoice');
            Schema::drop('payment_allocations');
        }
    }
};
