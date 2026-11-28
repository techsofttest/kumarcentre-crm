<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\ClinicWorkingDay;
use App\Models\Doctor;
use App\Models\DoctorScheduleExclusion;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DoctorAvailabilityService
{
    /**
     * Get the configured appointment duration in minutes.
     * Hierarchy:
     * 1. Appointment type specific override if exists on doctor (DoctorAppointmentType)
     * 2. Appointment type default (Procedure: 45, New Registration: 30, Review Consultation: 15)
     * 3. Doctor's default_appointment_duration
     * 4. Clinic default (15 mins)
     */
    public function getAppointmentDuration(
        Doctor $doctor,
        string|AppointmentType|null $appointmentType = null
    ): int {
        $typeEnum = null;
        if ($appointmentType instanceof AppointmentType) {
            $typeEnum = $appointmentType;
        } elseif (is_string($appointmentType) && $appointmentType !== '') {
            $typeEnum = AppointmentType::tryFrom($appointmentType);
        }

        if ($typeEnum !== null) {
            // Check if doctor has an appointment type override in doctor_appointment_types table
            $override = $doctor->appointmentTypes()
                ->where('appointment_type', $typeEnum->value)
                ->first();

            if ($override && $override->duration_minutes) {
                return (int) $override->duration_minutes;
            }

            // Defaults per appointment type
            return match ($typeEnum) {
                AppointmentType::Procedure => 15,
                AppointmentType::NewRegistration => 15,
                AppointmentType::ReviewConsultation => 15,
            };
        }

        return (int) ($doctor->default_appointment_duration ?: 15);
    }

    /**
     * Get the active working sessions and breaks for a date based on common clinic schedule.
     * Returns empty collection if clinic is closed on that day or full-day exclusion applies.
     *
     * @return Collection<int, array{start: string, end: string, breaks: array<int, array{start: string, end: string}>}>
     */
    public function getWorkingPeriodsForDate(Doctor $doctor, Carbon $date): Collection
    {
        $status = $this->getDateAvailabilityStatus($doctor, $date);

        if (! $status['available']) {
            return collect();
        }

        $dateStr = $date->format('Y-m-d');
        $dayOfWeek = (int) $date->dayOfWeek;

        // Retrieve common clinic working schedule for this day of week
        $workingDay = ClinicWorkingDay::with(['sessions.breaks'])
            ->where('day_of_week', $dayOfWeek)
            ->first();

        // Retrieve partial exclusions for this date (clinic-wide or doctor-specific)
        $partialExclusions = DoctorScheduleExclusion::query()
            ->whereDate('exclusion_date', $dateStr)
            ->where(function ($q) use ($doctor) {
                $q->whereNull('doctor_id')
                    ->orWhere('doctor_id', $doctor->id);
            })
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->where('start_time', '!=', '')
            ->where('end_time', '!=', '')
            ->where('start_time', '!=', '00:00:00')
            ->get();

        $periods = collect();

        foreach ($workingDay->sessions as $session) {
            $sessionBreaks = $session->breaks->map(fn ($b) => [
                'start' => $b->start_time,
                'end' => $b->end_time,
            ])->toArray();

            // Include partial exclusions as blocked intervals within the breaks list
            foreach ($partialExclusions as $ex) {
                $exStart = (string) $ex->start_time;
                $exEnd = (string) $ex->end_time;

                // If exclusion intersects or is within this session
                if ($exStart < $session->end_time && $exEnd > $session->start_time) {
                    $sessionBreaks[] = [
                        'start' => max($exStart, $session->start_time),
                        'end' => min($exEnd, $session->end_time),
                    ];
                }
            }

            $periods->push([
                'start' => $session->start_time,
                'end' => $session->end_time,
                'breaks' => $sessionBreaks,
            ]);
        }

        return $periods;
    }

    /**
     * Check date-level availability status and reason.
     *
     * @return array{available: bool, reason: string|null, exclusion?: array<string, mixed>|null}
     */
    public function getDateAvailabilityStatus(Doctor $doctor, Carbon $date): array
    {
        $dateStr = $date->format('Y-m-d');
        $dayOfWeek = (int) $date->dayOfWeek;

        // 1. Check for full-day clinic-wide or doctor-specific exclusion
        $fullDayExclusion = DoctorScheduleExclusion::query()
            ->with('doctor:id,name')
            ->whereDate('exclusion_date', $dateStr)
            ->where(function ($q) use ($doctor) {
                $q->whereNull('doctor_id')
                    ->orWhere('doctor_id', $doctor->id);
            })
            ->where(function ($q) {
                $q->whereNull('start_time')
                    ->orWhere('start_time', '')
                    ->orWhere('start_time', '00:00:00');
            })
            ->where(function ($q) {
                $q->whereNull('end_time')
                    ->orWhere('end_time', '')
                    ->orWhere('end_time', '00:00:00');
            })
            ->first();

        if ($fullDayExclusion) {
            $scope = $fullDayExclusion->doctor_id ? "Doctor {$doctor->name}" : 'Clinic-wide';
            $reason = $fullDayExclusion->reason ? ": {$fullDayExclusion->reason}" : '';

            return [
                'available' => false,
                'reason' => "Unavailable on this date due to {$scope} exclusion{$reason}.",
                'exclusion' => [
                    'id' => $fullDayExclusion->id,
                    'is_clinic_wide' => $fullDayExclusion->isClinicWide(),
                    'reason' => $fullDayExclusion->reason,
                ],
            ];
        }

        // 2. Check weekly working day schedule
        $workingDay = ClinicWorkingDay::with(['sessions.breaks'])
            ->where('day_of_week', $dayOfWeek)
            ->first();

        if (! $workingDay || ! $workingDay->is_working || $workingDay->sessions->isEmpty()) {
            $dayName = $date->format('l');

            return [
                'available' => false,
                'reason' => "Clinic is closed on {$dayName}s as per the operating schedule.",
                'exclusion' => null,
            ];
        }

        return [
            'available' => true,
            'reason' => null,
            'exclusion' => null,
        ];
    }

    /**
     * Check if a time slot is available for a doctor on a given date.
     */
    public function isSlotAvailable(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null
    ): bool {
        // 1. Check schedule, breaks and exclusions
        if (! $this->isDoctorAvailableDuring($doctor, $date, $startTime, $endTime)) {
            return false;
        }

        // 2. Check overlapping appointments
        return ! $this->hasOverlappingAppointment($doctor, $date, $startTime, $endTime, $excludeAppointmentId);
    }

    /**
     * Check whether a doctor is available within working sessions (not on break, not on exclusion).
     */
    public function isDoctorAvailableDuring(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime
    ): bool {
        $periods = $this->getWorkingPeriodsForDate($doctor, $date);

        if ($periods->isEmpty()) {
            return false;
        }

        foreach ($periods as $period) {
            $periodStart = $period['start'];
            $periodEnd = $period['end'];

            // Appointment must fall fully within this working session
            if ($startTime >= $periodStart && $endTime <= $periodEnd) {
                // Must not overlap any break or partial exclusion
                foreach ($period['breaks'] as $break) {
                    $breakStart = $break['start'];
                    $breakEnd = $break['end'];

                    // Overlap check
                    if ($startTime < $breakEnd && $endTime > $breakStart) {
                        return false;
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Check if there are overlapping blocking appointments for this doctor.
     */
    public function hasOverlappingAppointment(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null
    ): bool {
        $query = Appointment::where('doctor_id', $doctor->id)
            ->whereDate('appointment_date', $date->toDateString())
            ->whereIn('status', array_map(
                fn (AppointmentStatus $s) => $s->value,
                AppointmentStatus::blockingStatuses()
            ))
            ->where(function ($q) use ($startTime, $endTime) {
                $q->where('start_time', '<', $endTime)
                    ->where('end_time', '>', $startTime);
            });

        if ($excludeAppointmentId !== null) {
            $query->where('id', '!=', $excludeAppointmentId);
        }

        return $query->exists();
    }

    /**
     * Validate slot availability with human-friendly reason on failure.
     *
     * @return array{valid: bool, reason: string|null}
     */
    public function validateSlot(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null
    ): array {
        if ($endTime <= $startTime) {
            return ['valid' => false, 'reason' => 'End time must be after start time.'];
        }

        $slotStartDateTime = Carbon::parse($date->toDateString().' '.$startTime);
        if ($slotStartDateTime->lt(now())) {
            return ['valid' => false, 'reason' => 'Appointments cannot be scheduled before the current date and time.'];
        }

        if (! $this->isDoctorAvailableDuring($doctor, $date, $startTime, $endTime)) {
            return ['valid' => false, 'reason' => 'The selected time is outside clinic working hours, falls on a break, or is blocked by a schedule exclusion.'];
        }

        if ($this->hasOverlappingAppointment($doctor, $date, $startTime, $endTime, $excludeAppointmentId)) {
            return ['valid' => false, 'reason' => 'The selected time slot overlaps with an existing appointment for this doctor.'];
        }

        return ['valid' => true, 'reason' => null];
    }

    /**
     * Generate available slots for a doctor on a specific date.
     *
     * @return array<int, array{start_time: string, start_time_24: string, end_time: string, end_time_24: string, is_available: bool}>
     */
    public function getSlotsForDate(
        Doctor $doctor,
        Carbon $date,
        string|AppointmentType|null $appointmentType = null
    ): array {
        if ($date->lt(today())) {
            return [];
        }

        $periods = $this->getWorkingPeriodsForDate($doctor, $date);

        if ($periods->isEmpty()) {
            return [];
        }

        $duration = $this->getAppointmentDuration($doctor, $appointmentType);
        $slots = [];

        foreach ($periods as $period) {
            $current = Carbon::parse($date->toDateString().' '.$period['start']);
            $periodEnd = Carbon::parse($date->toDateString().' '.$period['end']);
            $breaks = $period['breaks'] ?? [];

            while ($current->copy()->addMinutes($duration)->lte($periodEnd)) {
                $slotStartStr = $current->format('H:i:s');
                $slotEndStr = $current->copy()->addMinutes($duration)->format('H:i:s');

                // Intra-day break / partial exclusion check
                $inBreak = false;
                foreach ($breaks as $b) {
                    if ($slotStartStr < $b['end'] && $slotEndStr > $b['start']) {
                        $inBreak = true;
                        break;
                    }
                }

                $isPast = $date->isToday() && $current->lt(now());

                if (! $inBreak && ! $isPast) {
                    $isAvailable = $this->isSlotAvailable(
                        $doctor,
                        $date,
                        $slotStartStr,
                        $slotEndStr
                    );

                    $slots[] = [
                        'start_time' => $current->format('h:i A'),
                        'start_time_24' => $slotStartStr,
                        'end_time' => $current->copy()->addMinutes($duration)->format('h:i A'),
                        'end_time_24' => $slotEndStr,
                        'is_available' => $isAvailable,
                    ];
                }

                $current->addMinutes($duration);
            }
        }

        return collect($slots)->unique('start_time_24')->values()->all();
    }
}
