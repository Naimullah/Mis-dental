<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ReconcileJournalSources extends Command
{
    protected $signature = 'finance:review-journals {clinic} {--ids : Include internal source IDs}';

    protected $description = 'Report unresolved journal links without posting or altering any balances';

    // Until accounting approves a posting rule, even a manual journal of the same value
    // cannot establish that the source has been accounted for.
    private const UNMAPPED = [
        'invoices' => ['issued', 'partly_paid', 'paid'],
        'patient_payments' => ['posted', 'reversed'],
        'patient_refunds' => ['paid'],
        'patient_credit_notes' => ['posted'],
        'expenses' => ['approved', 'partly_paid', 'paid'],
        'expense_payments' => ['posted', 'reversed'],
        'payroll_payments' => ['posted', 'reversed'],
        'financial_transfers' => ['posted', 'reversed'],
    ];

    public function handle(): int
    {
        $clinic = filter_var($this->argument('clinic'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $clinic || ! DB::table('clinics')->where('id', $clinic)->exists()) {
            $this->error('Specify an existing clinic ID.');

            return self::INVALID;
        }

        $issues = 0;
        foreach (self::UNMAPPED + ['supplier_payments' => ['posted', 'reversed'], 'laboratory_payments' => ['posted', 'reversed']] as $source => $states) {
            if (! Schema::hasTable($source)) {
                $this->error("Unavailable source: $source");
                $issues++;

                continue;
            }

            $rows = DB::table("$source as s")->where('s.clinic_id', $clinic)->whereIn('s.status', $states);
            // Cancellation and reversal share a status. Only a documented pre-post
            // cancellation can be excluded. Retain reversals and missing evidence for review.
            if (in_array($source, ['payroll_payments', 'expense_payments', 'financial_transfers'], true)) {
                $entity = substr($source, 0, -1);
                $rows->where(fn ($q) => $q->where('s.status', 'posted')->orWhereNotExists(fn ($audit) => $audit
                    ->from('audit_logs as a')->whereColumn('a.clinic_id', 's.clinic_id')
                    ->where('a.entity_type', $entity)->where('a.action', "clinic.{$entity}_cancelled")
                    ->where('a.result', 'success')->whereRaw('a.entity_id=CAST(s.id AS TEXT)')));
            }
            $reason = 'mapping review';
            if (! isset(self::UNMAPPED[$source])) {
                $reason = 'journal mismatch';
                $rows->whereNotExists(fn ($q) => $q->from('journal_entries as j')
                    ->whereColumn('j.id', 's.journal_entry_id')->whereColumn('j.clinic_id', 's.clinic_id')
                    ->where('j.source_module', $source)->whereRaw('j.source_event_key = CAST(s.id AS TEXT)')
                    ->whereColumn('j.currency_code', 's.currency_code')->whereColumn('j.status', 's.status')
                    ->whereExists(fn ($line) => $line->from('journal_entry_lines as l')
                        ->whereColumn('l.clinic_id', 's.clinic_id')->whereColumn('l.journal_entry_id', 'j.id')
                        ->whereColumn('l.financial_account_id', 's.financial_account_id')->whereColumn('l.credit', 's.amount'))
                    ->where(fn ($status) => $status->where('s.status', 'posted')->orWhereExists(fn ($reverse) => $reverse
                        ->from('journal_entries as r')->whereColumn('r.clinic_id', 'j.clinic_id')
                        ->whereColumn('r.reversal_of_id', 'j.id')->where('r.status', 'posted'))));
            }

            $count = 0;
            if ($this->option('ids')) {
                foreach ($rows->orderBy('s.id')->select('s.id', 's.status')->cursor() as $row) {
                    $this->line("$source #{$row->id} {$row->status} ($reason)");
                    $count++;
                }
            } else {
                $count = $rows->count();
            }
            if ($count) {
                $this->warn("$source ($reason): $count");
                $issues += $count;
            }
        }

        $this->info("Review items: $issues");

        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
