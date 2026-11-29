<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tooth_number_mappings', function (Blueprint $table): void {
            $table->foreignId('tooth_id')->constrained('teeth')->restrictOnUpdate()->restrictOnDelete();
            $table->string('numbering_system_code', 32);
            $table->string('display_code', 16);
            $table->primary(['tooth_id', 'numbering_system_code']);
            $table->unique(['numbering_system_code', 'display_code'], 'tooth_mappings_system_display_unique');
            $table->foreign('numbering_system_code', 'tooth_mappings_system_fk')
                ->references('code')->on('tooth_numbering_systems')->restrictOnUpdate()->restrictOnDelete();
        });

        // SQLite does not enforce the declared VARCHAR length.
        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER tooth_mappings_display_check_{$event} BEFORE {$event} ON tooth_number_mappings
                    WHEN length(trim(NEW.display_code)) = 0 OR length(NEW.display_code) > 16
                    BEGIN
                        SELECT RAISE(ABORT, 'Invalid tooth display code');
                    END
                    SQL);
            }
        } else {
            DB::statement('ALTER TABLE tooth_number_mappings ADD CONSTRAINT tooth_mappings_display_check CHECK (length(trim(display_code)) > 0)');
        }

        DB::table('tooth_numbering_systems')->insert(['code' => 'palmer', 'name' => 'Palmer', 'is_active' => false]);

        // Grouped in FDI quadrant order, from the midline outward.
        $universal = [
            '8 7 6 5 4 3 2 1', '9 10 11 12 13 14 15 16', '24 23 22 21 20 19 18 17', '25 26 27 28 29 30 31 32',
            'E D C B A', 'F G H I J', 'O N M L K', 'P Q R S T',
        ];
        $palmer = ['%s┘', '└%s', '┌%s', '%s┐'];
        $rows = [];

        foreach (DB::table('teeth')->get(['id', 'tooth_code']) as $tooth) {
            $quadrant = (int) $tooth->tooth_code[0] - 1;
            $position = (int) $tooth->tooth_code[1] - 1;

            foreach ([
                'fdi' => $tooth->tooth_code,
                'universal' => explode(' ', $universal[$quadrant])[$position],
                'palmer' => sprintf($palmer[$quadrant % 4], $quadrant < 4 ? $position + 1 : 'ABCDE'[$position]),
            ] as $system => $label) {
                $rows[] = ['tooth_id' => $tooth->id, 'numbering_system_code' => $system, 'display_code' => $label];
            }
        }

        DB::table('tooth_number_mappings')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('tooth_number_mappings');
        DB::table('tooth_numbering_systems')->where('code', 'palmer')->delete();
    }
};
