<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Notification deliveries currently require SQLite.');
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TABLE notification_deliveries (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                    branch_id BIGINT NOT NULL,
                    template_id BIGINT NOT NULL,
                    patient_id BIGINT NOT NULL,
                    channel VARCHAR(40) NOT NULL CHECK (channel IN ('email','sms','whatsapp')),
                    recipient_masked VARCHAR(160) NOT NULL CHECK (instr(recipient_masked,char(0)) = 0 AND
                        ((channel = 'email' AND recipient_masked = '***@***') OR
                         (channel <> 'email' AND recipient_masked GLOB '***[0-9][0-9]' AND length(recipient_masked) = 5
                            AND substr(recipient_masked,1,3) = '***'))),
                    provider_ref VARCHAR(40) NOT NULL CHECK (length(provider_ref) = 40 AND provider_ref NOT GLOB '*[^a-f0-9]*' AND instr(provider_ref,char(0)) = 0),
                    status VARCHAR(40) NOT NULL CHECK (status IN ('queued','sent','delivered','failed','cancelled')),
                    attempted_at DATETIME NOT NULL CHECK (datetime(attempted_at,'+0 seconds') IS attempted_at),
                    delivered_at DATETIME CHECK (delivered_at IS NULL OR
                        (datetime(delivered_at,'+0 seconds') IS delivered_at AND delivered_at >= attempted_at)),
                    error_code VARCHAR(40) CHECK (error_code IS NULL OR error_code IN ('unreachable','rejected','timeout')),
                    locale_code_snapshot VARCHAR(20) REFERENCES locales(code) ON DELETE RESTRICT,
                    rendered_content_hash CHAR(64) CHECK (rendered_content_hash IS NULL OR
                        (length(rendered_content_hash) = 64 AND rendered_content_hash NOT GLOB '*[^0-9a-f]*' AND instr(rendered_content_hash,char(0)) = 0)),
                    UNIQUE (clinic_id,provider_ref),
                    FOREIGN KEY (clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id) ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id,template_id) REFERENCES notification_templates(clinic_id,id) ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id,patient_id) REFERENCES patients(clinic_id,id) ON DELETE RESTRICT,
                    CHECK ((status = 'delivered') = (delivered_at IS NOT NULL)),
                    CHECK ((status = 'failed') = (error_code IS NOT NULL)),
                    CHECK (status NOT IN ('sent','delivered') OR (locale_code_snapshot IS NOT NULL AND rendered_content_hash IS NOT NULL))
                );
                CREATE INDEX deliveries_clinic ON notification_deliveries(clinic_id);
                CREATE INDEX deliveries_branch ON notification_deliveries(branch_id);
                CREATE INDEX deliveries_template ON notification_deliveries(template_id);
                CREATE INDEX deliveries_patient ON notification_deliveries(patient_id);
                CREATE INDEX deliveries_locale ON notification_deliveries(locale_code_snapshot);
                CREATE INDEX deliveries_timeline ON notification_deliveries(clinic_id,branch_id,attempted_at,id);

                CREATE TRIGGER deliveries_origin BEFORE INSERT ON notification_deliveries
                WHEN NEW.status <> 'queued'
                    OR EXISTS (SELECT 1 FROM notification_deliveries WHERE id = NEW.id
                        OR (clinic_id = NEW.clinic_id AND provider_ref = NEW.provider_ref))
                    OR NOT EXISTS (SELECT 1 FROM notification_templates WHERE clinic_id = NEW.clinic_id AND id = NEW.template_id
                        AND channel = NEW.channel AND (NEW.locale_code_snapshot IS NULL OR locale_code = NEW.locale_code_snapshot)
                        AND is_active = 1 AND deleted_at IS NULL)
                BEGIN SELECT RAISE(ABORT, 'Invalid delivery origin'); END;

                CREATE TRIGGER deliveries_transition BEFORE UPDATE ON notification_deliveries
                WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                    OR OLD.template_id IS NOT NEW.template_id OR OLD.patient_id IS NOT NEW.patient_id
                    OR OLD.channel IS NOT NEW.channel OR OLD.recipient_masked IS NOT NEW.recipient_masked
                    OR OLD.provider_ref IS NOT NEW.provider_ref OR OLD.attempted_at IS NOT NEW.attempted_at
                    OR OLD.locale_code_snapshot IS NOT NEW.locale_code_snapshot OR OLD.rendered_content_hash IS NOT NEW.rendered_content_hash
                    OR NOT ((OLD.status = 'queued' AND NEW.status IN ('sent','failed','cancelled'))
                        OR (OLD.status = 'sent' AND NEW.status IN ('delivered','failed')))
                    OR (NEW.status = 'sent' AND NOT EXISTS (SELECT 1 FROM notification_templates WHERE clinic_id = NEW.clinic_id
                        AND id = NEW.template_id AND channel = NEW.channel AND locale_code = NEW.locale_code_snapshot
                        AND is_active = 1 AND deleted_at IS NULL))
                BEGIN SELECT RAISE(ABORT, 'Invalid delivery transition'); END;

                CREATE TRIGGER deliveries_retain BEFORE DELETE ON notification_deliveries
                BEGIN SELECT RAISE(ABORT, 'Delivery history is retained'); END;

                CREATE TRIGGER delivery_template_history BEFORE UPDATE ON notification_templates
                WHEN (NEW.event_code IS NOT OLD.event_code OR NEW.channel IS NOT OLD.channel OR NEW.locale_code IS NOT OLD.locale_code
                    OR NEW.subject IS NOT OLD.subject OR NEW.body_template IS NOT OLD.body_template OR NEW.deleted_at IS NOT OLD.deleted_at)
                    AND EXISTS (SELECT 1 FROM notification_deliveries WHERE clinic_id = OLD.clinic_id AND template_id = OLD.id)
                BEGIN SELECT RAISE(ABORT, 'Delivery template is retained'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::table('notification_deliveries')->exists()) {
            throw new RuntimeException('Delivery history must be retained.');
        }
        DB::statement('DROP TRIGGER delivery_template_history');
        Schema::drop('notification_deliveries');
    }
};
