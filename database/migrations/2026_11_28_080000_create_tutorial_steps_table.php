<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P05.02 tutorial steps: one row per step per language. sort_order, applies_to_role and
 * is_active belong to the step and are kept identical across its languages by the service.
 * applies_to_role holds a role code (no foreign key: role codes are only unique among roles
 * without a clinic); empty means every user. No clinical data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite only accepts CHECK constraints in CREATE TABLE.
            DB::statement(<<<'SQL'
                CREATE TABLE tutorial_steps (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    step_code VARCHAR(60) NOT NULL,
                    locale_code VARCHAR(20) NOT NULL,
                    title VARCHAR(160) NOT NULL,
                    description TEXT NOT NULL,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    applies_to_role VARCHAR(100) NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    CONSTRAINT tutorial_steps_locale_fk FOREIGN KEY (locale_code) REFERENCES locales (code)
                        ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT tutorial_steps_code_check CHECK (
                        length(step_code) BETWEEN 2 AND 60 AND step_code GLOB '[a-z]*' AND step_code NOT GLOB '*[^a-z0-9_.]*'
                    ),
                    CONSTRAINT tutorial_steps_title_check CHECK (trim(title) <> ''),
                    CONSTRAINT tutorial_steps_order_check CHECK (sort_order BETWEEN 0 AND 9999),
                    CONSTRAINT tutorial_steps_active_check CHECK (is_active IN (0, 1))
                )
                SQL);
        } else {
            Schema::create('tutorial_steps', function (Blueprint $table) {
                $table->id();
                $table->string('step_code', 60);
                $table->string('locale_code', 20);
                $table->string('title', 160);
                $table->text('description');
                $table->integer('sort_order')->default(0);
                $table->string('applies_to_role', 100)->nullable();
                $table->boolean('is_active')->default(true);

                $table->foreign('locale_code', 'tutorial_steps_locale_fk')
                    ->references('code')->on('locales')
                    ->restrictOnUpdate()->restrictOnDelete();
            });

            DB::statement("ALTER TABLE tutorial_steps ADD CONSTRAINT tutorial_steps_code_check CHECK (step_code ~ '^[a-z][a-z0-9_.]{1,59}$')");
            DB::statement("ALTER TABLE tutorial_steps ADD CONSTRAINT tutorial_steps_title_check CHECK (trim(title) <> '')");
            DB::statement('ALTER TABLE tutorial_steps ADD CONSTRAINT tutorial_steps_order_check CHECK (sort_order BETWEEN 0 AND 9999)');
        }

        DB::statement('CREATE UNIQUE INDEX tutorial_steps_code_locale_unique ON tutorial_steps (step_code, locale_code)');
        DB::statement('CREATE INDEX tutorial_steps_listing_index ON tutorial_steps (is_active, sort_order, step_code)');
        DB::statement('CREATE INDEX tutorial_steps_locale_index ON tutorial_steps (locale_code)');
    }

    public function down(): void
    {
        Schema::dropIfExists('tutorial_steps');
    }
};
