<?php

namespace App\Models;

use App\Enums\PhysioBillingType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhysioBillingPlan extends Model
{
    use HasFactory;

    protected $fillable = [
        'referral_id',
        'billing_type',
        'session_charge',
        'package_name',
        'package_price',
        'included_sessions',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'billing_type' => PhysioBillingType::class,
            'session_charge' => 'decimal:2',
            'package_price' => 'decimal:2',
            'included_sessions' => 'integer',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(PhysiotherapyReferral::class, 'referral_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPackage(): bool
    {
        return $this->billing_type === PhysioBillingType::Package;
    }

    public function isPerSession(): bool
    {
        return $this->billing_type === PhysioBillingType::PerSession;
    }
}
