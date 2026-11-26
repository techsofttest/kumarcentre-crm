<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PhysioVisit extends Model
{
    use HasFactory;

    protected $fillable = [
        'referral_id',
        'patient_id',
        'physiotherapist_id',
        'status', // checked_in, in_progress, completed
        'checked_in_at',
        'checked_in_by',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(PhysiotherapyReferral::class, 'referral_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function physiotherapist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'physiotherapist_id');
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function session(): HasOne
    {
        return $this->hasOne(PhysioSession::class, 'physio_visit_id');
    }
}
