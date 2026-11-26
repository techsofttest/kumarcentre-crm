<?php

namespace App\Services;

use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

class AppointmentReferenceService
{
    private const COUNTER_GROUP = 'appointment';

    private const COUNTER_KEY = 'last_reference_number';

    /**
     * Generate a unique, concurrency-safe appointment reference (e.g. APT-000001).
     */
    public function generate(): string
    {
        return DB::transaction(function () {
            // Lock the settings row to prevent concurrent generation
            $setting = DB::table('settings')
                ->where('group', self::COUNTER_GROUP)
                ->where('key', self::COUNTER_KEY)
                ->lockForUpdate()
                ->first();

            $nextNumber = $setting ? ((int) $setting->value) + 1 : 1;

            DB::table('settings')->updateOrInsert(
                ['group' => self::COUNTER_GROUP, 'key' => self::COUNTER_KEY],
                ['value' => $nextNumber, 'updated_at' => now(), 'created_at' => now()]
            );

            return 'KC'.str_pad((string) $nextNumber, 6, '0', STR_PAD_LEFT);
        });
    }

    /**
     * Check whether a reference already exists (useful for imports).
     */
    public function exists(string $reference): bool
    {
        return Appointment::where('reference', $reference)->exists();
    }
}
