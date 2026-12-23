<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Patient extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'mobile_number',
        'alternate_contact_number',
        'email',
        'file_number',
        'date_of_birth',
        'age',
        'gender',
        'registration_date',
        'notes',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'date_of_birth' => 'date:Y-m-d',
        'age' => 'integer',
        'registration_date' => 'date:Y-m-d',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'age',
    ];

    /**
     * Get the patient's calculated age.
     */
    public function getAgeAttribute(): ?int
    {
        if (array_key_exists('age', $this->attributes) && $this->attributes['age'] !== null) {
            return (int) $this->attributes['age'];
        }

        return $this->date_of_birth?->age;
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function consultations(): HasMany
    {
        return $this->hasMany(Consultation::class);
    }

    public function physiotherapyReferrals(): HasMany
    {
        return $this->hasMany(PhysiotherapyReferral::class);
    }

    public function physioLedgerEntries(): HasMany
    {
        return $this->hasMany(PhysioLedgerEntry::class);
    }

    public function scopeSearch($query, string $search): Builder
    {
        return $query->where(function ($q) use ($search) {
            $q->where('name', 'like', "%{$search}%")
                ->orWhere('mobile_number', 'like', "%{$search}%")
                ->orWhere('file_number', 'like', "%{$search}%");
        });
    }
}
