<?php

namespace App\Models;

use App\Enums\PhysioAppointmentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PhysioAppointment extends Model
{
    use HasFactory;

    protected $fillable = [
        'appointment_number',
        'referral_id',
        'patient_id',
        'physiotherapist_id',
        'appointment_date',
        'start_time',
        'end_time',
        'buffer_minutes',
        'reserved_until',
        'status',
        'checked_in_at',
        'started_at',
        'completed_at',
        'cancellation_reason',
        'no_show_reason',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date:Y-m-d',
            'buffer_minutes' => 'integer',
            'status' => PhysioAppointmentStatus::class,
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

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function session(): HasOne
    {
        return $this->hasOne(PhysioSession::class, 'physio_appointment_id');
    }
}
