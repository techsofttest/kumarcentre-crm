<?php

namespace App\Services;

use App\Enums\AppointmentType;
use App\Models\Doctor;
use Carbon\Carbon;

class AppointmentAvailabilityService
{
    public function __construct(
        private readonly DoctorAvailabilityService $doctorAvailabilityService
    ) {}

    public function isSlotAvailable(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null
    ): bool {
        return $this->doctorAvailabilityService->isSlotAvailable(
            $doctor,
            $date,
            $startTime,
            $endTime,
            $excludeAppointmentId
        );
    }

    public function hasOverlappingAppointment(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null
    ): bool {
        return $this->doctorAvailabilityService->hasOverlappingAppointment(
            $doctor,
            $date,
            $startTime,
            $endTime,
            $excludeAppointmentId
        );
    }

    public function getDateAvailabilityStatus(Doctor $doctor, Carbon $date): array
    {
        return $this->doctorAvailabilityService->getDateAvailabilityStatus($doctor, $date);
    }

    /**
     * @return array{valid: bool, reason: string|null}
     */
    public function validateSlot(
        Doctor $doctor,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null
    ): array {
        return $this->doctorAvailabilityService->validateSlot(
            $doctor,
            $date,
            $startTime,
            $endTime,
            $excludeAppointmentId
        );
    }

    public function getAppointmentDuration(
        Doctor $doctor,
        string|AppointmentType|null $appointmentType = null
    ): int {
        return $this->doctorAvailabilityService->getAppointmentDuration($doctor, $appointmentType);
    }

    public function getSlotsForDate(
        Doctor $doctor,
        Carbon $date,
        string|AppointmentType|null $appointmentType = null
    ): array {
        return $this->doctorAvailabilityService->getSlotsForDate($doctor, $date, $appointmentType);
    }
}
