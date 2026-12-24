<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient payments currently require SQLite.');
        }
        DB::unprepared(<<<'SQL'
 CREATE TABLE account_balances (
 clinic_id INTEGER NOT NULL,
 financial_account_id INTEGER NOT NULL,
 balance NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK(typeof(balance) IN ('integer','real') AND abs(balance)<1000000000000000 AND round(balance,4)=balance),
 updated_at TIMESTAMPTZ NOT NULL,
 PRIMARY KEY(clinic_id,financial_account_id),
 FOREIGN KEY(clinic_id,financial_account_id) REFERENCES financial_accounts(clinic_id,id)
 );
 CREATE TABLE patient_payments (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 clinic_id INTEGER NOT NULL REFERENCES clinics(id),
 patient_id INTEGER NOT NULL,
 collected_at_branch_id INTEGER NOT NULL,
 receipt_no VARCHAR(40) NOT NULL CHECK(length(trim(receipt_no)) BETWEEN 1 AND 40),
 financial_account_id INTEGER NOT NULL,
 amount NUMERIC(19,4) NOT NULL CHECK(typeof(amount) IN ('integer','real') AND amount>0 AND amount<1000000000000000 AND round(amount,4)=amount),
 currency_code CHAR(3) NOT NULL REFERENCES currencies(code),
 payment_method VARCHAR(40) NOT NULL REFERENCES payment_methods(code) CHECK(length(trim(payment_method)) BETWEEN 1 AND 40),
 external_reference VARCHAR(40) CHECK(length(external_reference)<=40),
 paid_at TIMESTAMPTZ NOT NULL CHECK(datetime(paid_at) IS NOT NULL),
 status VARCHAR(40) NOT NULL CHECK(status IN ('pending','posted','reversed')),
 received_by INTEGER REFERENCES users(id),
 reversed_at TIMESTAMPTZ,
 reversal_reason TEXT,
 idempotency_key VARCHAR(80) NOT NULL CHECK(length(trim(idempotency_key)) BETWEEN 1 AND 80),
 UNIQUE(clinic_id,idempotency_key), UNIQUE(clinic_id,receipt_no), UNIQUE(clinic_id,id),
 FOREIGN KEY(clinic_id,patient_id) REFERENCES patients(clinic_id,id),
 FOREIGN KEY(clinic_id,collected_at_branch_id) REFERENCES clinic_branches(clinic_id,id),
 FOREIGN KEY(clinic_id,financial_account_id) REFERENCES financial_accounts(clinic_id,id),
 CHECK((status='reversed' AND datetime(reversed_at) IS NOT NULL AND reversal_reason IS NOT NULL AND length(trim(reversal_reason))>0)
 OR (status!='reversed' AND reversed_at IS NULL AND reversal_reason IS NULL))
 );
 CREATE TRIGGER payment_insert BEFORE INSERT ON patient_payments
 WHEN NEW.status!='pending' OR NOT EXISTS(SELECT 1 FROM financial_accounts WHERE clinic_id=NEW.clinic_id AND id=NEW.financial_account_id AND currency_code=NEW.currency_code AND (branch_id IS NULL OR branch_id=NEW.collected_at_branch_id))
 OR EXISTS(SELECT 1 FROM patient_payments WHERE id=NEW.id OR (clinic_id=NEW.clinic_id AND (receipt_no=NEW.receipt_no OR idempotency_key=NEW.idempotency_key)))
 BEGIN SELECT RAISE(ABORT,'Invalid or duplicate payment'); END;
 CREATE TRIGGER payment_transition BEFORE UPDATE ON patient_payments
 WHEN OLD.status='reversed' OR (OLD.status='posted' AND NEW.status!='reversed')
 OR (OLD.status='pending' AND NEW.status='reversed')
 OR OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.patient_id IS NOT NEW.patient_id
 OR OLD.collected_at_branch_id IS NOT NEW.collected_at_branch_id OR OLD.receipt_no IS NOT NEW.receipt_no
 OR OLD.idempotency_key IS NOT NEW.idempotency_key OR OLD.received_by IS NOT NEW.received_by
 OR OLD.financial_account_id IS NOT NEW.financial_account_id OR OLD.currency_code IS NOT NEW.currency_code
 OR OLD.paid_at IS NOT NEW.paid_at OR OLD.payment_method IS NOT NEW.payment_method
 OR (NEW.status!='pending' AND (OLD.amount IS NOT NEW.amount OR OLD.external_reference IS NOT NEW.external_reference))
 BEGIN SELECT RAISE(ABORT,'Protected payment'); END;
 CREATE TRIGGER payment_delete BEFORE DELETE ON patient_payments BEGIN SELECT RAISE(ABORT,'Protected payment'); END;
 SQL);
        foreach (['patient_id', 'collected_at_branch_id', 'financial_account_id', 'currency_code', 'received_by', 'payment_method'] as $field) {
            DB::statement("CREATE INDEX payments_{$field} ON patient_payments($field)");
        }
        DB::statement('CREATE INDEX payments_listing ON patient_payments(clinic_id,collected_at_branch_id,status,paid_at)');
    }

    public function down(): void
    {
        if (DB::table('patient_payments')->exists() || DB::table('account_balances')->exists()) {
            throw new RuntimeException('Payment history is protected.');
        }
        DB::statement('DROP TABLE patient_payments');
        DB::statement('DROP TABLE account_balances');
    }
};
