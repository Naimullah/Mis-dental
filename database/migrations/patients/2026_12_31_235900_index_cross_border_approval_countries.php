<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Single-column indexes for the two country foreign keys; the route index starts with the clinic. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cross_border_access_approvals', function (Blueprint $table): void {
            $table->index('source_country_code', 'cross_border_approvals_source_idx');
            $table->index('destination_country_code', 'cross_border_approvals_destination_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cross_border_access_approvals', function (Blueprint $table): void {
            $table->dropIndex('cross_border_approvals_source_idx');
            $table->dropIndex('cross_border_approvals_destination_idx');
        });
    }
};
