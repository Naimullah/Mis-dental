<?php

namespace App\Models\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Users\User;
use Database\Factories\Finance\FinancialAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A cash, bank or similar account of a legal entity (and optionally one branch). Clinic, legal entity, branch, code,
 * type, currency and creator are set once (use forceFill when creating); the name, the identifier and the three flags
 * can change. The identifier is a secret: encrypted at rest, hidden from serialization and never logged or audited.
 * Accounts are archived, never deleted. Times are UTC text, set by the service.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $legal_entity_id
 * @property int|null $branch_id
 * @property string $code
 * @property string $account_name
 * @property string $account_type
 * @property string $currency_code
 * @property string $account_identifier_encrypted
 * @property bool $is_default
 * @property bool $allow_negative
 * @property bool $is_active
 * @property int $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable(['account_name', 'account_identifier_encrypted', 'is_default', 'allow_negative', 'is_active'])]
#[Hidden(['account_identifier_encrypted'])]
class FinancialAccount extends Model
{
    /** @use HasFactory<FinancialAccountFactory> */
    use HasFactory, SoftDeletes;

    public const TYPES = ['cash', 'bank', 'mobile_wallet', 'card_settlement', 'other'];

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $attributes = ['is_default' => false, 'allow_negative' => false, 'is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['account_identifier_encrypted' => 'encrypted', 'is_default' => 'boolean', 'allow_negative' => 'boolean', 'is_active' => 'boolean',
            'created_at' => 'datetime', 'updated_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicLegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class, 'legal_entity_id');
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
