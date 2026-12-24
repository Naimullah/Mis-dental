<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('preferred_calendar_code', 32)->nullable();
            $table->string('preferred_numbering_system_code', 32)->nullable();
            $table->string('preferred_time_zone', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['preferred_calendar_code', 'preferred_numbering_system_code', 'preferred_time_zone']);
        });
    }
};
