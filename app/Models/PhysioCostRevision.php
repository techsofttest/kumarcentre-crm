<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhysioCostRevision extends Model
{
    use HasFactory;

    protected $fillable = [
        'referral_id',
        'previous_cost',
        'new_cost',
        'reason',
        'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'previous_cost' => 'decimal:2',
            'new_cost' => 'decimal:2',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(PhysiotherapyReferral::class, 'referral_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
