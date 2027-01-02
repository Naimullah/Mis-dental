<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lookup indexes the sheet asks for on clinic_branches (table 29) and dentists (table 39). */
return new class extends Migration
{
    private const INDEXES = [
        'clinic_branches' => [
            'country_iso2' => 'clinic_branches_country_idx',
            'currency_code' => 'clinic_branches_currency_idx',
            'default_locale_code' => 'clinic_branches_default_locale_idx',
        ],
        'dentists' => ['license_type_id' => 'dentists_license_type_idx'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes as $column => $index) {
                    $table->index($column, $index);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes as $index) {
                    $table->dropIndex($index);
                }
            });
        }
    }
};
