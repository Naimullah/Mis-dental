<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Subscription payments currently require SQLite.');
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TABLE subscription_payments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id > 0),
                    clinic_subscription_id BIGINT NOT NULL REFERENCES clinic_subscriptions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    payment_reference VARCHAR(40) NOT NULL UNIQUE CHECK(length(payment_reference) BETWEEN 1 AND 40
                        AND payment_reference NOT GLOB '*[^a-zA-Z0-9._:-]*' AND instr(payment_reference,char(0))=0),
                    amount NUMERIC(19,4) NOT NULL CHECK(typeof(amount) IN ('integer','real')
                        AND amount > 0 AND amount < 1000000000000000 AND round(amount,4)=amount),
                    currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT
                        CHECK(currency_code GLOB '[A-Z][A-Z][A-Z]'),
                    paid_at DATETIME CHECK(paid_at IS NULL OR datetime(paid_at,'+0 seconds') IS paid_at),
                    status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','confirmed','failed','reversed')),
                    idempotency_key VARCHAR(80) NOT NULL UNIQUE CHECK(length(idempotency_key)=64
                        AND idempotency_key NOT GLOB '*[^a-f0-9]*' AND instr(idempotency_key,char(0))=0),
                    CHECK((status IN ('confirmed','reversed')) = (paid_at IS NOT NULL))
                );
                CREATE INDEX subscription_payments_term_idx ON subscription_payments(clinic_subscription_id,id);
                CREATE INDEX subscription_payments_currency_idx ON subscription_payments(currency_code);

                CREATE TRIGGER subscription_payments_register BEFORE INSERT ON subscription_payments
                WHEN NEW.status <> 'pending'
                  OR NOT EXISTS (SELECT 1 FROM currencies WHERE code=NEW.currency_code AND is_active=1
                      AND minor_units BETWEEN 0 AND 4 AND round(NEW.amount,minor_units)=NEW.amount)
                  OR EXISTS (SELECT 1 FROM subscription_payments WHERE id=NEW.id OR payment_reference=NEW.payment_reference
                      OR idempotency_key=NEW.idempotency_key)
                BEGIN SELECT RAISE(ABORT,'Invalid or duplicate subscription payment'); END;

                CREATE TRIGGER subscription_payments_transition BEFORE UPDATE ON subscription_payments
                WHEN OLD.id IS NOT NEW.id OR OLD.clinic_subscription_id IS NOT NEW.clinic_subscription_id
                  OR OLD.payment_reference IS NOT NEW.payment_reference OR OLD.amount IS NOT NEW.amount
                  OR OLD.currency_code IS NOT NEW.currency_code OR OLD.idempotency_key IS NOT NEW.idempotency_key
                  OR NOT ((OLD.status='pending' AND NEW.status IN ('confirmed','failed'))
                      OR (OLD.status='confirmed' AND NEW.status='reversed' AND OLD.paid_at IS NEW.paid_at))
                BEGIN SELECT RAISE(ABORT,'Invalid subscription payment transition'); END;

                CREATE TRIGGER subscription_payments_retain BEFORE DELETE ON subscription_payments
                BEGIN SELECT RAISE(ABORT,'Retain subscription payment history'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::table('subscription_payments')->exists()) {
            throw new RuntimeException('Retain populated subscription payments.');
        }
        DB::statement('DROP TABLE subscription_payments');
    }
};
