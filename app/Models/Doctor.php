<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Doctor extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'name',
        'specialization_id',
        'mobile_number',
        'profile_photo',
        'default_appointment_duration',
        'consultation_fee',
        'public_profile_description',
        'is_active',
        'show_on_public_booking',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'show_on_public_booking' => 'boolean',
            'default_appointment_duration' => 'integer',
            'consultation_fee' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function specialization(): BelongsTo
    {
        return $this->belongsTo(Specialization::class);
    }

    public function appointmentTypes(): HasMany
    {
        return $this->hasMany(DoctorAppointmentType::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(DoctorSchedule::class)->orderBy('day_of_week')->orderBy('sort_order');
    }

    public function consultations(): HasMany
    {
        return $this->hasMany(Consultation::class);
    }

    public function physiotherapyReferrals(): HasMany
    {
        return $this->hasMany(PhysiotherapyReferral::class, 'referring_doctor_id');
    }

    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(DoctorScheduleException::class);
    }

    public function exclusions(): HasMany
    {
        return $this->hasMany(DoctorScheduleExclusion::class);
    }

    public function exceptions(): HasMany
    {
        return $this->scheduleExceptions();
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Get today's appointment count.
     */
    public function getTodaysAppointmentCountAttribute(): int
    {
        return $this->appointments()
            ->whereDate('appointment_date', today())
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->count();
    }
}
