<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data, after JournalEntrySeeder: two balancing lines on each demo draft that has none,
 * using two synthetic accounts. Local and test SQLite only.
 */
final class JournalEntryLineSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $entries = DB::table('journal_entries')->where(['source_module' => 'manual', 'source_event_key' => 'demo', 'status' => 'draft'])
            ->orderBy('id')->get(['id', 'clinic_id', 'branch_id']);
        foreach ($entries as $entry) {
            if (DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->exists()) {
                continue;
            }
            DB::transaction(function () use ($entry): void {
                $cash = $this->account((int) $entry->clinic_id, 'DEMO-1000', 'Demo cash', 'asset', 'debit');
                $capital = $this->account((int) $entry->clinic_id, 'DEMO-3000', 'Demo capital', 'equity', 'credit');
                if ($cash === null || $capital === null) {
                    return;
                }
                foreach ([[$cash, 100, 0], [$capital, 0, 100]] as [$account, $debit, $credit]) {
                    $id = DB::table('journal_entry_lines')->insertGetId([
                        'clinic_id' => $entry->clinic_id, 'journal_entry_id' => $entry->id, 'account_id' => $account,
                        'branch_id' => $entry->branch_id, 'debit' => $debit, 'credit' => $credit, 'description' => 'Demo line',
                    ]);
                    app(AuditTrail::class)->record('clinic.journal_entry_line_created', 'journal_entry_line', $id, null, source: 'console', clinicId: $entry->clinic_id, scope: 'clinic');
                }
            });
        }
    }

    /** The demo account, unless someone archived or deactivated it. */
    private function account(int $clinic, string $code, string $name, string $class, string $balance): ?int
    {
        DB::table('chart_of_accounts')->insertOrIgnore(['clinic_id' => $clinic, 'code' => $code, 'name' => $name,
            'account_class' => $class, 'normal_balance' => $balance, 'is_active' => true]);
        $id = DB::table('chart_of_accounts')->where(['clinic_id' => $clinic, 'code' => $code, 'is_active' => true])->whereNull('deleted_at')->value('id');

        return $id === null ? null : (int) $id;
    }
}
