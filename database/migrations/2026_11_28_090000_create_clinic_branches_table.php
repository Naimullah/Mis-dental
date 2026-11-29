<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P05 clinic branches.
 *
 * code is unique within its clinic and never changes. status: draft → active ⇄ suspended →
 * closed (final). An active branch must have country, time zone, currency and language.
 * A clinic has at most one main branch. (clinic_id, id) is unique so later tables can use a
 * composite foreign key that proves "this branch belongs to this clinic". Never deleted.
 */
return new class extends Migration
{
    private const STATUSES = "('draft', 'active', 'suspended', 'closed')";

    private const ACTIVE_CONFIG = "status <> 'active' OR (country_iso2 IS NOT NULL AND time_zone IS NOT NULL AND currency_code IS NOT NULL AND default_locale_code IS NOT NULL)";

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite only accepts CHECK constraints in CREATE TABLE.
            $statuses = self::STATUSES;
            $active = self::ACTIVE_CONFIG;
            DB::statement(<<<SQL
                CREATE TABLE clinic_branches (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    clinic_id INTEGER NOT NULL,
                    code VARCHAR(32) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    country_iso2 CHAR(2) NULL,
                    time_zone VARCHAR(64) NULL,
                    currency_code CHAR(3) NULL,
                    default_locale_code VARCHAR(20) NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'draft',
                    is_main_branch BOOLEAN NOT NULL DEFAULT 0,
                    opened_on DATE NULL,
                    created_at DATETIME NULL,
                    updated_at DATETIME NULL,
                    CONSTRAINT clinic_branches_clinic_fk FOREIGN KEY (clinic_id) REFERENCES clinics (id)
                        ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT clinic_branches_country_fk FOREIGN KEY (country_iso2) REFERENCES countries (iso2)
                        ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT clinic_branches_currency_fk FOREIGN KEY (currency_code) REFERENCES currencies (code)
                        ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT clinic_branches_locale_fk FOREIGN KEY (default_locale_code) REFERENCES locales (code)
                        ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT clinic_branches_code_check CHECK (
                        length(code) BETWEEN 2 AND 32 AND code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9-]*'
                    ),
                    CONSTRAINT clinic_branches_name_check CHECK (trim(name) <> ''),
                    CONSTRAINT clinic_branches_time_zone_check CHECK (time_zone IS NULL OR trim(time_zone) <> ''),
                    CONSTRAINT clinic_branches_status_check CHECK (status IN {$statuses}),
                    CONSTRAINT clinic_branches_main_check CHECK (is_main_branch IN (0, 1)),
                    CONSTRAINT clinic_branches_active_config_check CHECK ({$active})
                )
                SQL);
        } else {
            Schema::create('clinic_branches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('clinic_id');
                $table->string('code', 32);
                $table->string('name', 160);
                $table->char('country_iso2', 2)->nullable();
                $table->string('time_zone', 64)->nullable();
                $table->char('currency_code', 3)->nullable();
                $table->string('default_locale_code', 20)->nullable();
                $table->string('status', 20)->default('draft');
                $table->boolean('is_main_branch')->default(false);
                $table->date('opened_on')->nullable();
                $table->timestamps();

                $table->foreign('clinic_id', 'clinic_branches_clinic_fk')->references('id')->on('clinics')
                    ->restrictOnUpdate()->restrictOnDelete();
                $table->foreign('country_iso2', 'clinic_branches_country_fk')->references('iso2')->on('countries')
                    ->restrictOnUpdate()->restrictOnDelete();
                $table->foreign('currency_code', 'clinic_branches_currency_fk')->references('code')->on('currencies')
                    ->restrictOnUpdate()->restrictOnDelete();
                $table->foreign('default_locale_code', 'clinic_branches_locale_fk')->references('code')->on('locales')
                    ->restrictOnUpdate()->restrictOnDelete();
            });

            DB::statement("ALTER TABLE clinic_branches ADD CONSTRAINT clinic_branches_code_check CHECK (code ~ '^[A-Z0-9][A-Z0-9-]{1,31}$')");
            DB::statement("ALTER TABLE clinic_branches ADD CONSTRAINT clinic_branches_name_check CHECK (trim(name) <> '')");
            DB::statement("ALTER TABLE clinic_branches ADD CONSTRAINT clinic_branches_time_zone_check CHECK (time_zone IS NULL OR trim(time_zone) <> '')");
            DB::statement('ALTER TABLE clinic_branches ADD CONSTRAINT clinic_branches_status_check CHECK (status IN '.self::STATUSES.')');
            DB::statement('ALTER TABLE clinic_branches ADD CONSTRAINT clinic_branches_active_config_check CHECK ('.self::ACTIVE_CONFIG.')');
        }

        DB::statement('CREATE UNIQUE INDEX clinic_branches_code_unique ON clinic_branches (clinic_id, code)');
        DB::statement('CREATE UNIQUE INDEX clinic_branches_tenant_unique ON clinic_branches (clinic_id, id)');
        DB::statement('CREATE UNIQUE INDEX clinic_branches_one_main_unique ON clinic_branches (clinic_id) WHERE is_main_branch');
        DB::statement('CREATE INDEX clinic_branches_status_index ON clinic_branches (clinic_id, status)');
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_branches');
    }
};
