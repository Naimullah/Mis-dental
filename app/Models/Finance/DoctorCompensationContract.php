<?php

namespace App\Models\Finance;

use App\Enums\DoctorCompensationContractStatus;
use Database\Factories\Finance\DoctorCompensationContractFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class DoctorCompensationContract extends Model
{
    /** @use HasFactory<DoctorCompensationContractFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['base_salary'];

    protected function casts(): array
    {
        return ['status' => DoctorCompensationContractStatus::class, 'base_salary' => 'decimal:4', 'commission_percent' => 'decimal:5'];
    }

    protected static function newFactory(): DoctorCompensationContractFactory
    {
        return DoctorCompensationContractFactory::new();
    }
}
