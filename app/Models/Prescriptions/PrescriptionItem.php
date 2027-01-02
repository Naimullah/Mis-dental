<?php

namespace App\Models\Prescriptions;

use Database\Factories\Prescriptions\PrescriptionItemFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

#[Hidden([...self::FIELDS, 'medicine_id'])]
final class PrescriptionItem extends Model
{
    /** @use HasFactory<PrescriptionItemFactory> */
    use HasFactory;

    public const FIELDS = ['medicine_name_snapshot', 'strength', 'dose', 'route', 'frequency', 'duration', 'quantity', 'quantity_unit', 'instructions'];

    public $timestamps = false;

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class)->where('clinic_id', $this->getAttribute('clinic_id'));
    }

    /** @return Attribute<string, string|int> */
    protected function quantity(): Attribute
    {
        return Attribute::make(
            get: static fn (int $raw): string => intdiv($raw, 10000).'.'.str_pad((string) ($raw % 10000), 4, '0', STR_PAD_LEFT),
            set: static function (mixed $value): int {
                if (! self::validQuantity($value)) {
                    throw new InvalidArgumentException('Invalid prescription item quantity.');
                }
                [$whole, $fraction] = array_pad(explode('.', (string) $value), 2, '');

                return (int) $whole * 10000 + (int) str_pad($fraction, 4, '0');
            },
        );
    }

    public static function validQuantity(mixed $value): bool
    {
        return (is_string($value) || is_int($value))
            && preg_match('/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', (string) $value) === 1
            && preg_match('/[1-9]/', (string) $value) === 1;
    }

    protected static function booted(): void
    {
        static::deleting(static fn () => throw new LogicException('Prescription items are retained.'));
    }
}
