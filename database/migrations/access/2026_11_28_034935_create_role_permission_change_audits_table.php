<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'role_permission_change_audits',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('change_request_id')
                    ->unique()
                    ->constrained(
                        'role_permission_change_requests'
                    )
                    ->restrictOnDelete();

                $table->foreignId('role_id')
                    ->constrained('roles')
                    ->restrictOnDelete();

                $table->foreignId('permission_id')
                    ->constrained('permissions')
                    ->restrictOnDelete();

                $table->foreignId('performed_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string('operation', 10);

                $table->boolean('was_assigned');
                $table->boolean('is_assigned');

                $table->timestamp('created_at')
                    ->useCurrent();

                $table->index(
                    ['role_id', 'permission_id', 'created_at'],
                    'rpca_target_date_index'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'role_permission_change_audits'
        );
    }
};
