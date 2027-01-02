<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * For tests that poke a branch's status straight in the database to see how other features react
 * (for example suspended and back). The database normally refuses status moves outside the branch
 * lifecycle; this drops that one guard for the running test only (tests run in a transaction that is
 * rolled back, and SQLite rolls DDL back with it).
 */
trait BypassesBranchLifecycle
{
    protected function withoutBranchLifecycleGuard(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS clinic_branches_lifecycle');
    }
}
