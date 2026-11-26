<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhysioPaymentAllocation extends Model
{
    use HasFactory;

    protected $fillable = [
        'payment_entry_id',
        'charge_entry_id',
        'allocated_amount',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'allocated_amount' => 'decimal:2',
        ];
    }

    public function paymentEntry(): BelongsTo
    {
        return $this->belongsTo(PhysioLedgerEntry::class, 'payment_entry_id');
    }

    public function chargeEntry(): BelongsTo
    {
        return $this->belongsTo(PhysioLedgerEntry::class, 'charge_entry_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
