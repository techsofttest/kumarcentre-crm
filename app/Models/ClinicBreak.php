<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicBreak extends Model
{
    use HasFactory;

    protected $fillable = [
        'clinic_working_session_id',
        'start_time',
        'end_time',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(ClinicWorkingSession::class, 'clinic_working_session_id');
    }
}
