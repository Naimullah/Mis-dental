<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'role_permission_change_requests',
            function (Blueprint $table): void {
                $table->timestamp(
                    'owner_password_verified_at'
                )->nullable();
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'role_permission_change_requests',
            function (Blueprint $table): void {
                $table->dropColumn(
                    'owner_password_verified_at'
                );
            }
        );
    }
};
