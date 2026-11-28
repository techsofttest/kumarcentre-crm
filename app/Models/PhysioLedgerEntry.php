<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PhysioLedgerTransactionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PhysioLedgerEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'patient_id',
        'referral_id',
        'session_id',
        'transaction_type',
        'amount',
        'description',
        'transaction_date',
        'reference_number',
        'payment_method',
        'payment_reference',
        'notes',
        'idempotency_key',
        'created_by',
        'received_by',
        'reversed_entry_id',
        'reversal_reason',
    ];

    protected function casts(): array
    {
        return [
            'transaction_type' => PhysioLedgerTransactionType::class,
            'amount' => 'decimal:2',
            'transaction_date' => 'date:Y-m-d',
            'payment_method' => PaymentMethod::class,
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(PhysiotherapyReferral::class, 'referral_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PhysioSession::class, 'session_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_entry_id');
    }

    public function reversalEntries(): HasMany
    {
        return $this->hasMany(self::class, 'reversed_entry_id');
    }

    public function allocationsAsPayment(): HasMany
    {
        return $this->hasMany(PhysioPaymentAllocation::class, 'payment_entry_id');
    }

    public function allocationsAsCharge(): HasMany
    {
        return $this->hasMany(PhysioPaymentAllocation::class, 'charge_entry_id');
    }

    public function isCharge(): bool
    {
        return in_array($this->transaction_type, [
            PhysioLedgerTransactionType::PackageCharge,
            PhysioLedgerTransactionType::SessionCharge,
        ], true);
    }

    public function isPaymentOrCredit(): bool
    {
        return in_array($this->transaction_type, [
            PhysioLedgerTransactionType::PaymentReceived,
            PhysioLedgerTransactionType::AdvanceCredit,
        ], true);
    }

    public function isReversed(): bool
    {
        return $this->reversalEntries()->exists();
    }

    public function getAllocatedAmountAttribute(): float
    {
        if ($this->isCharge()) {
            return (float) $this->allocationsAsCharge()->sum('allocated_amount');
        }

        if ($this->isPaymentOrCredit()) {
            return (float) $this->allocationsAsPayment()->sum('allocated_amount');
        }

        return 0.0;
    }

    public function getUnallocatedAmountAttribute(): float
    {
        $allocated = $this->allocated_amount;
        $total = (float) $this->amount;

        return max(0.0, round($total - $allocated, 2));
    }
}
