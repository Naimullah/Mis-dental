<?php

namespace App\Models\Finance;

use App\Enums\JournalEntryStatus;
use Database\Factories\Finance\JournalEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Table 137. Protected: written only through JournalEntries and never deleted. The accounting
 * date stays a plain Y-m-d string.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $legal_entity_id
 * @property int|null $branch_id
 * @property string $journal_no
 * @property string $accounting_date
 * @property string $currency_code
 * @property string|null $description
 * @property string $source_module
 * @property string $source_event_key
 * @property JournalEntryStatus $status
 * @property int $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon $created_at
 * @property int|null $reversal_of_id
 */
final class JournalEntry extends Model
{
    /** @use HasFactory<JournalEntryFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'legal_entity_id' => 'integer',
            'branch_id' => 'integer',
            'status' => JournalEntryStatus::class,
            'created_by' => 'integer',
            'posted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): JournalEntryFactory
    {
        return JournalEntryFactory::new();
    }
}
