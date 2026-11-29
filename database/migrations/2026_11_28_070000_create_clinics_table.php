<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P05.01 clinics (tenants).
 *
 * code is the tenant identity: unique, upper case, never changed after creation.
 * status: draft → active ⇄ suspended → closed (closed is final). Activation also needs an
 * active main branch, which the service checks. Clinics are never deleted.
 */
return new class extends Migration
{
    private const STATUSES = "('draft', 'active', 'suspended', 'closed')";

    private const FACILITY_TYPES = "('dental_clinic', 'dental_hospital', 'polyclinic', 'mobile_unit', 'other')";

    private const OWNERSHIP_TYPES = "('private', 'public', 'ngo', 'academic', 'other')";

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite only accepts CHECK constraints in CREATE TABLE.
            $statuses = self::STATUSES;
            $facilities = self::FACILITY_TYPES;
            $ownerships = self::OWNERSHIP_TYPES;
            DB::statement(<<<SQL
                CREATE TABLE clinics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    code VARCHAR(32) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    short_name VARCHAR(80) NULL,
                    facility_type VARCHAR(30) NOT NULL,
                    ownership_type VARCHAR(30) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'draft',
                    default_locale_code VARCHAR(20) NOT NULL,
                    logo_storage_key VARCHAR(500) NULL,
                    created_at DATETIME NULL,
                    updated_at DATETIME NULL,
                    CONSTRAINT clinics_locale_fk FOREIGN KEY (default_locale_code) REFERENCES locales (code)
                        ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT clinics_code_check CHECK (
                        length(code) BETWEEN 2 AND 32 AND code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9-]*'
                    ),
                    CONSTRAINT clinics_name_check CHECK (trim(name) <> ''),
                    CONSTRAINT clinics_status_check CHECK (status IN {$statuses}),
                    CONSTRAINT clinics_facility_type_check CHECK (facility_type IN {$facilities}),
                    CONSTRAINT clinics_ownership_type_check CHECK (ownership_type IN {$ownerships})
                )
                SQL);
        } else {
            Schema::create('clinics', function (Blueprint $table) {
                $table->id();
                $table->string('code', 32);
                $table->string('name', 160);
                $table->string('short_name', 80)->nullable();
                $table->string('facility_type', 30);
                $table->string('ownership_type', 30);
                $table->string('status', 20)->default('draft');
                $table->string('default_locale_code', 20);
                $table->string('logo_storage_key', 500)->nullable();
                $table->timestamps();

                $table->foreign('default_locale_code', 'clinics_locale_fk')
                    ->references('code')->on('locales')
                    ->restrictOnUpdate()->restrictOnDelete();
            });

            DB::statement("ALTER TABLE clinics ADD CONSTRAINT clinics_code_check CHECK (code ~ '^[A-Z0-9][A-Z0-9-]{1,31}$')");
            DB::statement("ALTER TABLE clinics ADD CONSTRAINT clinics_name_check CHECK (trim(name) <> '')");
            DB::statement('ALTER TABLE clinics ADD CONSTRAINT clinics_status_check CHECK (status IN '.self::STATUSES.')');
            DB::statement('ALTER TABLE clinics ADD CONSTRAINT clinics_facility_type_check CHECK (facility_type IN '.self::FACILITY_TYPES.')');
            DB::statement('ALTER TABLE clinics ADD CONSTRAINT clinics_ownership_type_check CHECK (ownership_type IN '.self::OWNERSHIP_TYPES.')');
        }

        DB::statement('CREATE UNIQUE INDEX clinics_code_unique ON clinics (code)');
        DB::statement('CREATE INDEX clinics_status_index ON clinics (status)');
        DB::statement('CREATE INDEX clinics_locale_index ON clinics (default_locale_code)');
    }

    public function down(): void
    {
        Schema::dropIfExists('clinics');
    }
};
