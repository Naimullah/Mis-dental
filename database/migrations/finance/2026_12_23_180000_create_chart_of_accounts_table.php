<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $id = DB::getDriverName() === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        DB::statement(<<<SQL
            CREATE TABLE chart_of_accounts (
                id {$id}, clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                code VARCHAR(40) NOT NULL CHECK(length(trim(code)) BETWEEN 1 AND 40),
                name VARCHAR(180) NOT NULL CHECK(length(trim(name)) BETWEEN 1 AND 180),
                parent_id BIGINT NULL,
                account_class VARCHAR(40) NOT NULL CHECK(account_class IN ('asset','liability','equity','revenue','expense')),
                normal_balance VARCHAR(40) NOT NULL CHECK(normal_balance IN ('debit','credit')),
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK(is_active IN(FALSE,TRUE)),
                deleted_at TIMESTAMP NULL,
                UNIQUE(clinic_id,id), UNIQUE(clinic_id,code),
                FOREIGN KEY(clinic_id,parent_id) REFERENCES chart_of_accounts(clinic_id,id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX chart_of_accounts_parent_idx ON chart_of_accounts(clinic_id,parent_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('chart_of_accounts');
    }
};
