<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P05.03 tutorial progress: one completion per user, tenant and step.
 * clinic_id is empty for platform users' own progress. step_code has no foreign key
 * (steps have one row per language); the service checks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutorial_progress', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('step_code', 60);
            $table->timestamp('completed_at');

            $table->foreign('clinic_id', 'tutorial_progress_clinic_fk')
                ->references('id')->on('clinics')
                ->restrictOnUpdate()->restrictOnDelete();
            $table->foreign('user_id', 'tutorial_progress_user_fk')
                ->references('id')->on('users')
                ->restrictOnUpdate()->restrictOnDelete();
            $table->index('user_id', 'tutorial_progress_user_index');
        });

        // Clinic progress: unique per clinic, user and step.
        DB::statement('CREATE UNIQUE INDEX tutorial_progress_clinic_user_step_unique ON tutorial_progress (clinic_id, user_id, step_code)');
        // Platform progress (no clinic): NULLs are distinct in unique keys, so this needs its own index.
        DB::statement('CREATE UNIQUE INDEX tutorial_progress_platform_user_step_unique ON tutorial_progress (user_id, step_code) WHERE clinic_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('tutorial_progress');
    }
};
