<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_identity_documents', function (Blueprint $table): void {
            $table->index(['clinic_id', 'patient_id', 'document_type_id', 'issuing_country_code'], 'patient_documents_owner_type_country');
        });
    }

    public function down(): void
    {
        Schema::table('patient_identity_documents', function (Blueprint $table): void {
            $table->dropIndex('patient_documents_owner_type_country');
        });
    }
};
