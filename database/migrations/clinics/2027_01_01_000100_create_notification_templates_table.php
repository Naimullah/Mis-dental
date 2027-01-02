<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Notification templates currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE notification_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                event_code VARCHAR(40) NOT NULL CHECK (length(event_code) BETWEEN 1 AND 40 AND event_code NOT GLOB '*[^a-z0-9_]*'),
                channel VARCHAR(40) NOT NULL CHECK (length(channel) BETWEEN 1 AND 40 AND channel NOT GLOB '*[^a-z0-9_]*'),
                locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON DELETE RESTRICT CHECK (length(locale_code) BETWEEN 1 AND 20),
                subject VARCHAR(160) NOT NULL CHECK (length(trim(subject)) > 0 AND length(subject) <= 160
                    AND instr(subject,char(10)) = 0 AND instr(subject,char(13)) = 0 AND instr(subject,char(0)) = 0),
                body_template TEXT NOT NULL CHECK (length(trim(body_template,char(9,10,13,32))) > 0 AND instr(body_template,char(0)) = 0),
                is_active BOOLEAN NOT NULL CHECK (is_active IN (0,1)),
                deleted_at DATETIME CHECK (deleted_at IS NULL OR (is_active = 0 AND datetime(deleted_at,'+0 seconds') IS deleted_at)),
                UNIQUE (clinic_id, id)
            );
            CREATE UNIQUE INDEX notification_templates_current
                ON notification_templates(clinic_id,event_code,channel,locale_code) WHERE deleted_at IS NULL;
            CREATE INDEX notification_templates_clinic ON notification_templates(clinic_id);
            CREATE INDEX notification_templates_locale ON notification_templates(locale_code);

            CREATE TRIGGER notification_templates_create BEFORE INSERT ON notification_templates
            WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM notification_templates WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND event_code = NEW.event_code AND channel = NEW.channel
                    AND locale_code = NEW.locale_code AND deleted_at IS NULL))
            BEGIN SELECT RAISE(ABORT, 'Invalid or duplicate notification template'); END;

            CREATE TRIGGER notification_templates_change BEFORE UPDATE ON notification_templates
            WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id
                OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                OR (OLD.deleted_at IS NOT NEW.deleted_at AND
                    (OLD.is_active OR NEW.is_active OR OLD.event_code IS NOT NEW.event_code OR OLD.channel IS NOT NEW.channel
                     OR OLD.locale_code IS NOT NEW.locale_code OR OLD.subject IS NOT NEW.subject OR OLD.body_template IS NOT NEW.body_template))
                OR (NEW.deleted_at IS NULL AND EXISTS (SELECT 1 FROM notification_templates WHERE id <> OLD.id
                    AND clinic_id = NEW.clinic_id AND event_code = NEW.event_code AND channel = NEW.channel
                    AND locale_code = NEW.locale_code AND deleted_at IS NULL))
            BEGIN SELECT RAISE(ABORT, 'Invalid notification template change'); END;

            CREATE TRIGGER notification_templates_retain BEFORE DELETE ON notification_templates
            BEGIN SELECT RAISE(ABORT, 'Notification templates are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('notification_templates')->exists()) {
            throw new RuntimeException('Retain notification template history.');
        }
        Schema::drop('notification_templates');
    }
};
