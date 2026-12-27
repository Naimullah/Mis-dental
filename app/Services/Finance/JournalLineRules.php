<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What makes a journal line fit its entry. Shared by line writes, header edits and posting. */
final class JournalLineRules
{
    /** The line table may not be migrated yet. */
    public static function available(): bool
    {
        return Schema::hasTable('journal_entry_lines');
    }

    /**
     * The first reason the line cannot be on an entry with this header, or null.
     *
     * @param  array{clinic_id: int, legal_entity_id: int, branch_id: int|null, currency_code: string}  $header
     * @param  array{account_id: int, financial_account_id: int|null, branch_id: int|null, debit: string, credit: string}  $line
     * @param  bool  $usable  also require active accounts; a header edit only checks that the line still fits
     * @return array{0: string, 1: string}|null the field and the message
     */
    public function problem(array $header, array $line, bool $usable = true): ?array
    {
        $clinic = $header['clinic_id'];
        $branch = $line['branch_id'];

        if ($header['branch_id'] !== null && $branch !== $header['branch_id']) {
            return ['branch_id', 'The line must use the branch of the entry.'];
        }
        if ($branch !== null && ! DB::table('clinic_branches')->where(['clinic_id' => $clinic, 'id' => $branch,
            'legal_entity_id' => $header['legal_entity_id']])->exists()) {
            return ['branch_id', 'Choose a branch of the selected legal entity.'];
        }

        $scale = max(0, (int) DB::table('currencies')->where('code', $header['currency_code'])->value('minor_units'));
        foreach (['debit', 'credit'] as $side) {
            $amount = BigDecimal::of($line[$side]);
            if (! $amount->isEqualTo($amount->toScale($scale, RoundingMode::Down))) {
                return [$side, 'The amount has more decimals than the currency allows.'];
            }
        }

        if ($usable) {
            $account = DB::table('chart_of_accounts')->where(['clinic_id' => $clinic, 'id' => $line['account_id'], 'is_active' => true])
                ->whereNull('deleted_at')->sharedLock()->exists();
            if (! $account) {
                return ['account_id', 'Choose an active account of this clinic.'];
            }
            if (DB::table('chart_of_accounts')->where(['clinic_id' => $clinic, 'parent_id' => $line['account_id']])->whereNull('deleted_at')->exists()) {
                return ['account_id', 'Choose an account without sub-accounts.'];
            }
        }

        if ($line['financial_account_id'] !== null) {
            $query = DB::table('financial_accounts')->where(['clinic_id' => $clinic, 'id' => $line['financial_account_id'],
                'legal_entity_id' => $header['legal_entity_id'], 'currency_code' => $header['currency_code']])
                ->where(fn ($where) => $where->whereNull('branch_id')->orWhere('branch_id', $branch));
            if ($usable) {
                $query->where('is_active', true)->whereNull('deleted_at')->sharedLock();
            }
            if (! $query->exists()) {
                return ['financial_account_id', 'Choose a financial account that matches the legal entity, currency and branch.'];
            }
        }

        return null;
    }
}
