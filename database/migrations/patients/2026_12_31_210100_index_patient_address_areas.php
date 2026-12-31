<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_addresses', function (Blueprint $table): void {
            $table->index(['country_code', 'administrative_area_id'], 'patient_address_country_area');
            $table->index('administrative_area_id', 'patient_address_area');
        });
    }

    public function down(): void
    {
        Schema::table('patient_addresses', function (Blueprint $table): void {
            $table->dropIndex('patient_address_country_area');
            $table->dropIndex('patient_address_area');
        });
    }
};
