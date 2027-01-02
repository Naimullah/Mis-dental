<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reserve at most one pending installment. Posted history remains immutable.
 * Existing payments are full settlements and keep their original identities.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE payroll_payments ADD COLUMN amount_specified BOOLEAN NOT NULL DEFAULT FALSE');
            DB::statement("CREATE UNIQUE INDEX payroll_payments_pending ON payroll_payments (clinic_id, payroll_id) WHERE status = 'pending'");
            DB::statement('DROP INDEX payroll_payments_one_live');

            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared(<<<'SQL'
                    CREATE FUNCTION guard_payroll_installment() RETURNS trigger LANGUAGE plpgsql AS $$
                    DECLARE net numeric;
                    BEGIN
                        IF TG_OP = 'UPDATE' THEN
                            IF OLD.amount IS DISTINCT FROM NEW.amount OR OLD.amount_specified IS DISTINCT FROM NEW.amount_specified
                                OR OLD.payroll_id <> NEW.payroll_id OR OLD.clinic_id <> NEW.clinic_id
                                OR OLD.currency_code <> NEW.currency_code OR OLD.status = 'reversed'
                                OR (OLD.status = 'posted' AND NEW.status <> 'reversed') THEN
                                RAISE EXCEPTION 'Immutable payroll payment';
                            END IF;
                            IF NEW.status = 'reversed' THEN RETURN NEW; END IF;
                        ELSIF NEW.status <> 'pending' THEN
                            RAISE EXCEPTION 'Payment must start pending';
                        END IF;
                        SELECT net_snapshot INTO net FROM payrolls WHERE clinic_id = NEW.clinic_id AND id = NEW.payroll_id
                            AND currency_code = NEW.currency_code AND status = 'approved' FOR UPDATE;
                        IF net IS NULL OR NEW.amount + COALESCE((SELECT SUM(amount) FROM payroll_payments WHERE
                            clinic_id = NEW.clinic_id AND payroll_id = NEW.payroll_id AND status = 'posted'),0) > net THEN
                            RAISE EXCEPTION 'Payment exceeds outstanding payroll';
                        END IF;
                        RETURN NEW;
                    END; $$;
                    CREATE TRIGGER payroll_installment BEFORE INSERT OR UPDATE ON payroll_payments
                        FOR EACH ROW EXECUTE FUNCTION guard_payroll_installment();
                    SQL);

                return;
            }

            // Compare in ten-thousandths to match the four-place payroll snapshots.
            DB::unprepared(<<<'SQL'
                DROP TRIGGER payroll_payments_replace;
                DROP TRIGGER payroll_payments_start;
                DROP TRIGGER payrolls_moves;
                DROP TRIGGER commission_workflow;

                CREATE TRIGGER payroll_payments_replace BEFORE INSERT ON payroll_payments
                WHEN EXISTS (SELECT 1 FROM payroll_payments WHERE id = NEW.id OR (clinic_id = NEW.clinic_id
                    AND (payment_no = NEW.payment_no OR idempotency_key = NEW.idempotency_key
                    OR (payroll_id = NEW.payroll_id AND status = 'pending'))))
                BEGIN SELECT RAISE(ABORT, 'payroll_payments_replace'); END;

                CREATE TRIGGER payroll_payments_start BEFORE INSERT ON payroll_payments
                WHEN NEW.status <> 'pending' OR NEW.journal_entry_id IS NOT NULL OR NEW.amount_specified NOT IN (0,1)
                OR NOT EXISTS (
                    SELECT 1 FROM payrolls p WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payroll_id
                    AND p.status = 'approved' AND p.currency_code = NEW.currency_code
                    AND ROUND(NEW.amount*10000) + COALESCE((SELECT SUM(ROUND(x.amount*10000)) FROM payroll_payments x
                        WHERE x.clinic_id = p.clinic_id AND x.payroll_id = p.id AND x.status = 'posted'),0)
                        <= ROUND(p.net_snapshot*10000))
                BEGIN SELECT RAISE(ABORT, 'payroll_payments_start'); END;

                CREATE TRIGGER payroll_payments_mode BEFORE UPDATE OF amount_specified ON payroll_payments
                WHEN OLD.amount_specified IS NOT NEW.amount_specified
                BEGIN SELECT RAISE(ABORT, 'Immutable payment mode'); END;

                CREATE TRIGGER payrolls_moves BEFORE UPDATE ON payrolls WHEN OLD.status <> NEW.status AND NOT (
                    (OLD.status = 'draft' AND NEW.status IN ('approved','reversed'))
                    OR (OLD.status = 'approved' AND NEW.status IN ('paid','reversed'))
                    OR (OLD.status = 'paid' AND NEW.status = 'reversed')
                    OR (OLD.status = 'paid' AND NEW.status = 'approved'
                        AND EXISTS (SELECT 1 FROM payroll_payments x WHERE x.clinic_id = OLD.clinic_id AND x.payroll_id = OLD.id AND x.status = 'reversed')
                        AND COALESCE((SELECT SUM(ROUND(x.amount*10000)) FROM payroll_payments x WHERE x.clinic_id = OLD.clinic_id
                            AND x.payroll_id = OLD.id AND x.status = 'posted'),0) < ROUND(OLD.net_snapshot*10000)))
                BEGIN SELECT RAISE(ABORT, 'payrolls_moves'); END;

                CREATE TRIGGER payroll_installment_settled BEFORE UPDATE OF status ON payrolls
                WHEN NEW.status = 'paid' AND EXISTS (SELECT 1 FROM payroll_payments x
                    WHERE x.clinic_id = NEW.clinic_id AND x.payroll_id = NEW.id AND x.status <> 'reversed')
                    AND COALESCE((SELECT SUM(ROUND(x.amount*10000)) FROM payroll_payments x
                        WHERE x.clinic_id = NEW.clinic_id AND x.payroll_id = NEW.id AND x.status = 'posted'),0) <> ROUND(NEW.net_snapshot*10000)
                BEGIN SELECT RAISE(ABORT, 'Payroll has an outstanding balance'); END;

                CREATE TRIGGER commission_workflow BEFORE UPDATE ON doctor_commission_entries WHEN
                    OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.dentist_id IS NOT NEW.dentist_id
                    OR OLD.contract_id IS NOT NEW.contract_id OR OLD.procedure_id IS NOT NEW.procedure_id
                    OR OLD.payment_allocation_id IS NOT NEW.payment_allocation_id OR OLD.branch_id IS NOT NEW.branch_id
                    OR OLD.basis_amount IS NOT NEW.basis_amount OR OLD.rate_percent IS NOT NEW.rate_percent
                    OR OLD.earned_amount IS NOT NEW.earned_amount OR OLD.currency_code IS NOT NEW.currency_code
                    OR OLD.accrued_on IS NOT NEW.accrued_on OR NOT (
                    (OLD.status='accrued' AND NEW.status IN ('approved','reversed'))
                    OR (OLD.status='approved' AND NEW.status IN ('paid','reversed'))
                    OR (OLD.status='paid' AND NEW.status='reversed')
                    OR (OLD.status='paid' AND NEW.status='approved' AND EXISTS (
                        SELECT 1 FROM payroll_items i JOIN payrolls p ON p.clinic_id = i.clinic_id AND p.id = i.payroll_id
                        WHERE i.clinic_id = OLD.clinic_id AND i.commission_entry_id = OLD.id AND p.status = 'paid'
                        AND EXISTS (SELECT 1 FROM payroll_payments x WHERE x.clinic_id = p.clinic_id AND x.payroll_id = p.id AND x.status = 'reversed')
                        AND COALESCE((SELECT SUM(ROUND(y.amount*10000)) FROM payroll_payments y WHERE y.clinic_id = p.clinic_id
                            AND y.payroll_id = p.id AND y.status = 'posted'),0) < ROUND(p.net_snapshot*10000))))
                BEGIN SELECT RAISE(ABORT, 'commission_workflow'); END;
                SQL);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('A single-payment schema cannot retain installment history. Restore a verified pre-migration snapshot.');
    }
};
