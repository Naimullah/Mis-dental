<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_duplicate_reviews', function (Blueprint $table): void {
            $table->index(['clinic_id', 'candidate_patient_id', 'matched_patient_id', 'reviewed_by'], 'patient_reviews_pair_reviewer');
        });
    }

    public function down(): void
    {
        Schema::table('patient_duplicate_reviews', function (Blueprint $table): void {
            $table->dropIndex('patient_reviews_pair_reviewer');
        });
    }
};
