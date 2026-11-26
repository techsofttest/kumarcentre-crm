<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClinicWorkingSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'clinic_working_day_id',
        'start_time',
        'end_time',
        'sort_order',
    ];

    public function workingDay(): BelongsTo
    {
        return $this->belongsTo(ClinicWorkingDay::class, 'clinic_working_day_id');
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(ClinicBreak::class)->orderBy('start_time');
    }
}
