<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentAllocation extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $casts = ['applied_amount' => 'decimal:4', 'applied_at' => 'immutable_datetime'];
}
