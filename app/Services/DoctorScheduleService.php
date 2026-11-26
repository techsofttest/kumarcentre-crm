<?php

namespace App\Services;

use App\Enums\ScheduleExceptionType;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\DoctorScheduleException;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DoctorScheduleService
{
    /**
     * Get all working schedule periods for a doctor on a given date.
     * Returns a collection of ['start' => '09:00', 'end' => '13:00'] arrays.
     *
     * @return Collection<int, array{start: string, end: string}>
     */
    public function getWorkingPeriodsForDate(Doctor $doctor, Carbon $date): Collection
    {
        $dayOfWeek = (int) $date->dayOfWeek;

        // Check for full-day blocking exceptions
        $fullDayException = DoctorScheduleException::where('doctor_id', $doctor->id)
            ->whereDate('date', $date->toDateString())
            ->whereIn('exception_type', [
                ScheduleExceptionType::Leave->value,
                ScheduleExceptionType::PublicHoliday->value,
                ScheduleExceptionType::BlockedDate->value,
            ])
            ->whereNull('start_time')
            ->whereNull('end_time')
            ->exists();

        if ($fullDayException) {
            return collect();
        }

        // Get additional hours exceptions for this day
        $additionalHours = DoctorScheduleException::where('doctor_id', $doctor->id)
            ->whereDate('date', $date->toDateString())
            ->where('exception_type', ScheduleExceptionType::AdditionalHours->value)
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->get();

        // Get blocked period exceptions
        $blockedPeriods = DoctorScheduleException::where('doctor_id', $doctor->id)
            ->whereDate('date', $date->toDateString())
            ->where('exception_type', ScheduleExceptionType::BlockedPeriod->value)
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->get();

        // Get recurring schedule for this day
        $schedules = DoctorSchedule::where('doctor_id', $doctor->id)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_working', true)
            ->orderBy('sort_order')
            ->with('breaks')
            ->get();

        $periods = collect();

        foreach ($schedules as $schedule) {
            $periods->push([
                'start' => $schedule->period_start,
                'end' => $schedule->period_end,
                'breaks' => $schedule->breaks->map(fn ($b) => [
                    'start' => $b->break_start,
                    'end' => $b->break_end,
                ])->toArray(),
            ]);
        }

        // Add additional hours
        foreach ($additionalHours as $extra) {
            $periods->push([
                'start' => $extra->start_time,
                'end' => $extra->end_time,
                'breaks' => [],
            ]);
        }

        // Remove blocked periods from results
        if ($blockedPeriods->isNotEmpty()) {
            $periods = $periods->filter(function ($period) use ($blockedPeriods) {
                foreach ($blockedPeriods as $blocked) {
                    // If the blocked period overlaps with this period, exclude it
                    if ($blocked->start_time <= $period['end'] && $blocked->end_time >= $period['start']) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        return $periods;
    }

    /**
     * Check whether a doctor is scheduled to work during a given time range on a date.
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

            // Appointment must fall within this period
            if ($startTime >= $periodStart && $endTime <= $periodEnd) {
                // Check it doesn't fall in a break
                foreach ($period['breaks'] as $break) {
                    $breakStart = $break['start'];
                    $breakEnd = $break['end'];

                    // Overlaps with break?
                    if ($startTime < $breakEnd && $endTime > $breakStart) {
                        return false;
                    }
                }

                return true;
            }
        }

        return false;
    }
}
