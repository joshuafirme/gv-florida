<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaynamicsPaymentAttempt extends Model
{
    protected $guarded = [];

    protected $casts = ['response' => 'array', 'reconciled_at' => 'datetime'];

    public function scopeRequiringReconciliation($query)
    {
        return $query->whereIn('status', ['uncertain', 'review', 'creating', 'paid']);
    }

    public function deposit()
    {
        return $this->belongsTo(Deposit::class);
    }
}
