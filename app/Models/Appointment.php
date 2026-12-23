<?php

namespace App\Models;

use App\Enums\AppointmentPaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\ReminderResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'reference',
        'patient_id',
        'doctor_id',
        'assigned_physio_id',
        'appointment_type',
        'appointment_date',
        'start_time',
        'end_time',
        'consultation_fee',
        'payment_status',
        'paid_amount',
        'status',
        'reminder_response',
        'reminder_response_at',
        'cancellation_reason',
        'rejection_reason',
        'internal_notes',
        'patient_notes',
        'physio_completion_notes',
        'created_by',
        'confirmed_by',
        'confirmed_at',
        'checked_in_by',
        'checked_in_at',
        'check_in_type',
        'check_in_remarks',
        'consultation_started_at',
        'consultation_completed_at',
        'cancelled_by',
        'cancelled_at',
        'completed_by',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'appointment_type' => AppointmentType::class,
            'appointment_date' => 'date:Y-m-d',
            'consultation_fee' => 'decimal:2',
            'payment_status' => AppointmentPaymentStatus::class,
            'paid_amount' => 'decimal:2',
            'status' => AppointmentStatus::class,
            'reminder_response' => ReminderResponse::class,
            'reminder_response_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'consultation_started_at' => 'datetime',
            'consultation_completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function consultation(): HasOne
    {
        return $this->hasOne(Consultation::class);
    }

    public function physiotherapyReferrals(): HasMany
    {
        return $this->hasMany(PhysiotherapyReferral::class);
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function assignedPhysiotherapist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_physio_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(AppointmentStatusHistory::class)->latest();
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AppointmentNote::class)->latest();
    }

    public function whatsappLogs(): HasMany
    {
        return $this->hasMany(WhatsAppMessageLog::class)->latest();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(AppointmentPayment::class)->orderBy('paid_at')->orderBy('id');
    }

    public function getOutstandingAmountAttribute(): float
    {
        return max(0.0, round((float) $this->consultation_fee - (float) $this->paid_amount, 2));
    }

    public function requiresConsultationPayment(): bool
    {
        return $this->appointment_type === AppointmentType::NewRegistration
            && $this->payment_status === AppointmentPaymentStatus::Pending
            && round((float) $this->consultation_fee, 2) > 0;
    }

    /**
     * Whether this appointment blocks the doctor's availability.
     */
    public function isBlocking(): bool
    {
        return in_array($this->status, AppointmentStatus::blockingStatuses(), strict: true);
    }

    public function scopeBlocking($query): Builder
    {
        return $query->whereIn('status', array_map(
            fn (AppointmentStatus $s) => $s->value,
            AppointmentStatus::blockingStatuses()
        ));
    }
}
