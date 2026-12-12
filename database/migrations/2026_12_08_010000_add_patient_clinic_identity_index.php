<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('The patient grant parent index is approved for SQLite only.');
        }

        DB::statement('CREATE UNIQUE INDEX patients_clinic_id_id_unique ON patients (clinic_id, id)');
    }

    public function down(): void
    {
        if (Schema::hasTable('patient_branch_access')) {
            throw new RuntimeException('Roll back the patient branch access table before removing its parent index.');
        }

        DB::statement('DROP INDEX patients_clinic_id_id_unique');
    }
};
