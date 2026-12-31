<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table 173: the address categories become current, permanent and mailing. SQLite cannot change a CHECK, so the empty
 * table is rebuilt from its own stored definition: same columns, keys, indexes and guards. It refuses to run when the
 * table holds any row, so no address is ever silently re-categorised or lost.
 */
return new class extends Migration
{
    private const BEFORE = "'home','work','other'";

    private const AFTER = "'current','permanent','mailing'";

    public function up(): void
    {
        $this->change(self::BEFORE, self::AFTER);
    }

    public function down(): void
    {
        $this->change(self::AFTER, self::BEFORE);
    }

    private function change(string $from, string $to): void
    {
        if (DB::table('patient_addresses')->exists()) {
            throw new RuntimeException('Address categories cannot change while patient addresses exist.');
        }
        DB::transaction(function () use ($from, $to): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE patient_addresses DROP CONSTRAINT patient_addresses_address_type_check');
                DB::statement("ALTER TABLE patient_addresses ADD CONSTRAINT patient_addresses_address_type_check CHECK(address_type IN ($to))");

                return;
            }

            // Includes guards on other tables that read this one (an area in use cannot be archived).
            $objects = collect(DB::select("SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL
                AND (tbl_name = 'patient_addresses' OR (type = 'trigger' AND sql LIKE '%patient_addresses%'))"));
            $table = str_replace("address_type IN ($from)", "address_type IN ($to)", $objects->firstWhere('type', 'table')->sql, $count);
            if ($count !== 1) {
                throw new RuntimeException('Unexpected patient address definition.');
            }
            foreach ($objects->where('type', 'trigger') as $trigger) {
                DB::unprepared("DROP TRIGGER {$trigger->name}");
            }
            DB::unprepared('DROP TABLE patient_addresses');
            DB::unprepared($table);
            foreach ($objects->where('type', '!=', 'table') as $object) {
                DB::unprepared($object->sql);
            }
        });
    }
};
