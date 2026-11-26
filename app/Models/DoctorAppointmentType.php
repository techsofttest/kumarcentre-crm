<?php

namespace App\Models;

use App\Enums\AppointmentType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DoctorAppointmentType extends Model
{
    use HasFactory;

    protected $fillable = [
        'doctor_id',
        'appointment_type',
        'duration_minutes',
    ];

    protected function casts(): array
    {
        return [
            'appointment_type' => AppointmentType::class,
            'duration_minutes' => 'integer',
        ];
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
