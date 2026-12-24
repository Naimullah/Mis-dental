<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_translations', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained()->restrictOnUpdate()->restrictOnDelete();
            $table->string('locale_code', 20);
            $table->string('display_name', 160);
            $table->text('description')->nullable();
            $table->primary(['role_id', 'locale_code']);
            $table->foreign('locale_code')->references('code')->on('locales')->restrictOnUpdate()->restrictOnDelete();
            $table->index('locale_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_translations');
    }
};
