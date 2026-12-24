<?php

namespace App\Models\Finance;

use App\Enums\InvoiceStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\Finance\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One patient invoice. Only the due date and the notes of a draft are fillable: identity, state, number and totals
 * are set by the service (totals will come from invoice lines). Notes are sensitive: hidden from serialization and
 * never logged or audited. Invoices are never deleted. Times are UTC text, set by the service.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $legal_entity_id
 * @property int $patient_id
 * @property string|null $invoice_no
 * @property Carbon|null $issue_date
 * @property Carbon|null $due_date
 * @property string $currency_code
 * @property InvoiceStatus $status
 * @property string $subtotal_snapshot
 * @property string $discount_total_snapshot
 * @property string $tax_total_snapshot
 * @property string $grand_total_snapshot
 * @property string|null $notes
 * @property int|null $issued_by
 * @property Carbon|null $issued_at
 * @property string|null $issue_locale_code
 * @property string|null $issue_time_zone
 * @property int $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['due_date', 'notes'])]
#[Hidden(['notes'])]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $attributes = ['status' => 'draft', 'subtotal_snapshot' => 0, 'discount_total_snapshot' => 0, 'tax_total_snapshot' => 0, 'grand_total_snapshot' => 0];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('Invoices are never deleted.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => InvoiceStatus::class, 'issued_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime',
            'subtotal_snapshot' => 'decimal:4', 'discount_total_snapshot' => 'decimal:4', 'tax_total_snapshot' => 'decimal:4', 'grand_total_snapshot' => 'decimal:4'];
    }

    /** @return Attribute<Carbon|null, string|\DateTimeInterface|null> */
    protected function issueDate(): Attribute
    {
        return $this->day();
    }

    /** @return Attribute<Carbon|null, string|\DateTimeInterface|null> */
    protected function dueDate(): Attribute
    {
        return $this->day();
    }

    /**
     * A calendar day, stored as `Y-m-d` text (a `date` cast would write the time too, which the table refuses).
     *
     * @return Attribute<Carbon|null, string|\DateTimeInterface|null>
     */
    private function day(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): ?Carbon => is_string($value) ? Carbon::createFromFormat('!Y-m-d', $value) : null,
            set: fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value,
        );
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /** @return BelongsTo<ClinicLegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class, 'legal_entity_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('id');
    }

    /** @return HasMany<InvoiceEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(InvoiceEvent::class)->orderBy('id');
    }
}
