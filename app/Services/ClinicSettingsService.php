<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

class ClinicSettingsService
{
    private const CACHE_KEY = 'clinic_settings';

    private const CACHE_TTL = 3600;

    /** @var array<string, array<string, mixed>> */
    private array $defaults = [
        'clinic' => [
            'name' => 'Clinic',
            'contact_number' => '',
            'email' => '',
            'address' => '',
        ],
        'appointment' => [
            'default_duration' => 15,
            'default_slot_interval' => 15,
            'minimum_booking_notice' => 60,
            'maximum_advance_booking_days' => 30,
        ],
        'regional' => [
            'timezone' => 'UTC',
            'date_format' => 'Y-m-d',
            'time_format' => 'H:i',
        ],
    ];

    public function get(string $group, string $key, mixed $default = null): mixed
    {
        $settings = $this->all();

        return $settings[$group][$key] ?? $default ?? $this->defaults[$group][$key] ?? null;
    }

    public function set(string $group, string $key, mixed $value): void
    {
        Setting::setValue($group, $key, $value);
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @param  array<string, array<string, mixed>>  $data
     */
    public function setMany(array $data): void
    {
        foreach ($data as $group => $values) {
            foreach ($values as $key => $value) {
                Setting::setValue($group, $key, $value);
            }
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            $settings = Setting::all()->groupBy('group');
            $result = $this->defaults;

            foreach ($settings as $group => $groupSettings) {
                foreach ($groupSettings as $setting) {
                    $result[$group][$setting->key] = $setting->value;
                }
            }

            return $result;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function group(string $group): array
    {
        return $this->all()[$group] ?? $this->defaults[$group] ?? [];
    }

    public function timezone(): string
    {
        return $this->get('regional', 'timezone', 'UTC');
    }

    public function dateFormat(): string
    {
        return $this->get('regional', 'date_format', 'Y-m-d');
    }

    public function timeFormat(): string
    {
        return $this->get('regional', 'time_format', 'H:i');
    }

    public function defaultAppointmentDuration(): int
    {
        return (int) $this->get('appointment', 'default_duration', 15);
    }
}
