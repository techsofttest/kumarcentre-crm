<?php

namespace App\Models;

use App\Enums\DayOfWeek;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClinicWorkingDay extends Model
{
    use HasFactory;

    protected $fillable = [
        'day_of_week',
        'is_working',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => DayOfWeek::class,
            'is_working' => 'boolean',
        ];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ClinicWorkingSession::class)->orderBy('sort_order')->orderBy('start_time');
    }
}
