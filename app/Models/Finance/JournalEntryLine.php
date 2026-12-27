<?php

namespace App\Models\Finance;

use Database\Factories\Finance\JournalEntryLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 143. Written only through JournalEntryLines (and the reversal in JournalEntries), and only
 * while the entry is a draft.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $journal_entry_id
 * @property int $account_id
 * @property int|null $financial_account_id
 * @property int|null $branch_id
 * @property string $debit
 * @property string $credit
 * @property string|null $description
 */
final class JournalEntryLine extends Model
{
    /** @use HasFactory<JournalEntryLineFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'journal_entry_id' => 'integer',
            'account_id' => 'integer',
            'financial_account_id' => 'integer',
            'branch_id' => 'integer',
            'debit' => 'decimal:4',
            'credit' => 'decimal:4',
        ];
    }

    protected static function newFactory(): JournalEntryLineFactory
    {
        return JournalEntryLineFactory::new();
    }
}
