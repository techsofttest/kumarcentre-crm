<?php

namespace App\Services;

use App\Enums\PhysioAppointmentStatus;
use App\Models\ClinicWorkingDay;
use App\Models\DoctorScheduleExclusion;
use App\Models\PhysioAppointment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PhysioAvailabilityService
{
    public function getDefaultDurationMinutes(): int
    {
        $val = DB::table('settings')
            ->where('group', 'physio')
            ->where('key', 'default_duration_minutes')
            ->value('value');

        return $val ? max(5, (int) $val) : 30;
    }

    public function getBufferMinutes(): int
    {
        $val = DB::table('settings')
            ->where('group', 'physio')
            ->where('key', 'buffer_minutes')
            ->value('value');

        return $val !== null ? max(0, (int) $val) : 10;
    }

    /**
     * Generate available physiotherapy slots for a given date.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableSlots(Carbon $date, ?int $durationMinutes = null): array
    {
        $duration = $durationMinutes ?? $this->getDefaultDurationMinutes();
        $buffer = $this->getBufferMinutes();

        if ($date->isPast() && ! $date->isToday()) {
            return [];
        }

        // Check clinic-wide holiday/exclusion
        $isHoliday = DoctorScheduleExclusion::whereNull('doctor_id')
            ->whereDate('exclusion_date', $date->toDateString())
            ->exists();

        if ($isHoliday) {
            return [];
        }

        $sessions = $this->getWorkingSessionsForDate($date);
        if (empty($sessions)) {
            return [];
        }

        $existingAppointments = PhysioAppointment::whereDate('appointment_date', $date->toDateString())
            ->whereIn('status', PhysioAppointmentStatus::blockingValues())
            ->get(['start_time', 'reserved_until']);

        $now = Carbon::now();
        $slots = [];

        foreach ($sessions as $session) {
            $cursor = Carbon::parse($date->toDateString().' '.$session['start_time']);
            $sessionEnd = Carbon::parse($date->toDateString().' '.$session['end_time']);

            while ($cursor->copy()->addMinutes($duration)->lte($sessionEnd)) {
                $slotStart = $cursor->copy();
                $slotEnd = $cursor->copy()->addMinutes($duration);
                $reservedUntil = $slotEnd->copy()->addMinutes($buffer);

                // Ensure reserved period does not exceed session closing time
                if ($reservedUntil->gt($sessionEnd)) {
                    break;
                }

                // Exclude past slots on today's date
                if ($date->isToday() && $slotStart->lte($now)) {
                    $cursor->addMinutes($duration + $buffer);

                    continue;
                }

                // Check break overlaps against full [slotStart, reservedUntil)
                $overlapsBreak = false;
                foreach ($session['breaks'] as $brk) {
                    $brkStart = Carbon::parse($date->toDateString().' '.$brk['start_time']);
                    $brkEnd = Carbon::parse($date->toDateString().' '.$brk['end_time']);
                    if ($slotStart->lt($brkEnd) && $reservedUntil->gt($brkStart)) {
                        $overlapsBreak = true;
                        break;
                    }
                }

                if ($overlapsBreak) {
                    $cursor->addMinutes($duration + $buffer);

                    continue;
                }

                // Check existing appointment overlaps against full [slotStart, reservedUntil)
                $overlapsBooking = false;
                foreach ($existingAppointments as $apt) {
                    $aptStart = Carbon::parse($date->toDateString().' '.$apt->start_time);
                    $aptReservedUntil = Carbon::parse($date->toDateString().' '.$apt->reserved_until);
                    if ($slotStart->lt($aptReservedUntil) && $reservedUntil->gt($aptStart)) {
                        $overlapsBooking = true;
                        break;
                    }
                }

                if (! $overlapsBooking) {
                    $slots[] = [
                        'start_time' => $slotStart->format('H:i:s'),
                        'end_time' => $slotEnd->format('H:i:s'),
                        'reserved_until' => $reservedUntil->format('H:i:s'),
                        'label' => $slotStart->format('h:i A').' – '.$slotEnd->format('h:i A'),
                        'duration_minutes' => $duration,
                        'buffer_minutes' => $buffer,
                    ];
                }

                $cursor->addMinutes($duration + $buffer);
            }
        }

        return $slots;
    }

    /**
     * Validate a specific slot for booking or rescheduling (must be called inside DB::transaction with lock).
     *
     * @return array{valid: bool, reason?: string, end_time?: string, reserved_until?: string}
     */
    public function validateSlot(
        Carbon $date,
        string $startTime,
        int $durationMinutes,
        int $bufferMinutes,
        ?int $ignoreAppointmentId = null
    ): array {
        if ($date->isPast() && ! $date->isToday()) {
            return ['valid' => false, 'reason' => 'Cannot book appointments in the past.'];
        }

        $isHoliday = DoctorScheduleExclusion::whereNull('doctor_id')
            ->whereDate('exclusion_date', $date->toDateString())
            ->exists();

        if ($isHoliday) {
            return ['valid' => false, 'reason' => 'Clinic is closed on the selected date.'];
        }

        $sessions = $this->getWorkingSessionsForDate($date);
        if (empty($sessions)) {
            return ['valid' => false, 'reason' => 'Clinic is closed on this day of the week.'];
        }

        $slotStart = Carbon::parse($date->toDateString().' '.$startTime);
        $slotEnd = $slotStart->copy()->addMinutes($durationMinutes);
        $reservedUntil = $slotEnd->copy()->addMinutes($bufferMinutes);

        if ($date->isToday() && $slotStart->lte(Carbon::now())) {
            return ['valid' => false, 'reason' => 'Cannot book a time slot that has already passed.'];
        }

        $fitsSession = false;
        foreach ($sessions as $session) {
            $sStart = Carbon::parse($date->toDateString().' '.$session['start_time']);
            $sEnd = Carbon::parse($date->toDateString().' '.$session['end_time']);
            if ($slotStart->gte($sStart) && $reservedUntil->lte($sEnd)) {
                $fitsSession = true;
                foreach ($session['breaks'] as $brk) {
                    $brkStart = Carbon::parse($date->toDateString().' '.$brk['start_time']);
                    $brkEnd = Carbon::parse($date->toDateString().' '.$brk['end_time']);
                    if ($slotStart->lt($brkEnd) && $reservedUntil->gt($brkStart)) {
                        return ['valid' => false, 'reason' => 'Selected time slot overlaps a clinic break period.'];
                    }
                }
                break;
            }
        }

        if (! $fitsSession) {
            return ['valid' => false, 'reason' => 'Selected time slot (including buffer) is outside clinic working hours.'];
        }

        $existing = PhysioAppointment::whereDate('appointment_date', $date->toDateString())
            ->whereIn('status', PhysioAppointmentStatus::blockingValues())
            ->when($ignoreAppointmentId, fn ($q) => $q->where('id', '!=', $ignoreAppointmentId))
            ->lockForUpdate()
            ->get(['start_time', 'reserved_until']);

        foreach ($existing as $apt) {
            $aptStart = Carbon::parse($date->toDateString().' '.$apt->start_time);
            $aptReserved = Carbon::parse($date->toDateString().' '.$apt->reserved_until);
            if ($slotStart->lt($aptReserved) && $reservedUntil->gt($aptStart)) {
                return ['valid' => false, 'reason' => 'Selected time slot conflicts with an existing physiotherapy appointment or its buffer period.'];
            }
        }

        return [
            'valid' => true,
            'end_time' => $slotEnd->format('H:i:s'),
            'reserved_until' => $reservedUntil->format('H:i:s'),
        ];
    }

    /**
     * @return array<int, array{start_time: string, end_time: string, breaks: array<int, array{start_time: string, end_time: string}>}>
     */
    private function getWorkingSessionsForDate(Carbon $date): array
    {
        $dayOfWeek = $date->dayOfWeek; // 0 = Sunday .. 6 = Saturday

        $workingDay = ClinicWorkingDay::with('sessions.breaks')
            ->where('day_of_week', $dayOfWeek)
            ->first();

        if ($workingDay) {
            if (! $workingDay->is_working) {
                return [];
            }

            return $workingDay->sessions->map(fn ($s) => [
                'start_time' => $s->start_time,
                'end_time' => $s->end_time,
                'breaks' => $s->breaks->map(fn ($b) => [
                    'start_time' => $b->start_time,
                    'end_time' => $b->end_time,
                ])->all(),
            ])->all();
        }

        // Default fallback if clinic_working_days has not been seeded yet: Mon-Sat 09:00-18:00, Lunch 13:00-14:00
        if ($dayOfWeek === Carbon::SUNDAY) {
            return [];
        }

        return [
            [
                'start_time' => '09:00:00',
                'end_time' => '18:00:00',
                'breaks' => [
                    ['start_time' => '13:00:00', 'end_time' => '14:00:00'],
                ],
            ],
        ];
    }
}
