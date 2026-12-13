<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_branch_access', function (Blueprint $table): void {
            $table->index('granted_by', 'patient_branch_access_granted_by_idx');
            $table->index('revoked_by', 'patient_branch_access_revoked_by_idx');
        });
    }

    public function down(): void
    {
        Schema::table('patient_branch_access', function (Blueprint $table): void {
            $table->dropIndex('patient_branch_access_granted_by_idx');
            $table->dropIndex('patient_branch_access_revoked_by_idx');
        });
    }
};
