<?php

namespace App\Models\Patients;

use Database\Factories\Patients\PatientToothEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class PatientToothEvent extends Model
{
    /** @use HasFactory<PatientToothEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Tooth events are append-only.'));
        static::deleting(static fn () => throw new LogicException('Tooth events are append-only.'));
    }
}
