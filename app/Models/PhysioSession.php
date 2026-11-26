<?php

namespace App\Models;

use App\Enums\PhysioSessionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PhysioSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'referral_id',
        'physio_visit_id',
        'physio_appointment_id',
        'session_number',
        'physiotherapist_id',
        'started_by',
        'started_at',
        'completed_at',
        'treatment_performed',
        'patient_response',
        'progress_remarks',
        'additional_notes',
        'status',
        'charge_amount',
    ];

    protected function casts(): array
    {
        return [
            'session_number' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'status' => PhysioSessionStatus::class,
            'charge_amount' => 'decimal:2',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(PhysiotherapyReferral::class, 'referral_id');
    }

    public function physioAppointment(): BelongsTo
    {
        return $this->belongsTo(PhysioAppointment::class, 'physio_appointment_id');
    }

    public function physiotherapist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'physiotherapist_id');
    }

    public function ledgerEntry(): HasOne
    {
        return $this->hasOne(PhysioLedgerEntry::class, 'session_id');
    }

    public function isInProgress(): bool
    {
        return $this->status === PhysioSessionStatus::InProgress;
    }

    public function isCompleted(): bool
    {
        return $this->status === PhysioSessionStatus::Completed;
    }
}
