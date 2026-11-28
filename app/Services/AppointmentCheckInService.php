<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentCheckInService
{
    public const LATE_CHECK_IN_WARNING = 'The scheduled appointment time has passed. Are you sure you want to check in this patient?';

    public function __construct(
        private readonly AppointmentStatusService $statusService
    ) {}

    /**
     * Determine dynamically whether an appointment is a No Show without modifying the database.
     */
    public function isDynamicNoShow(Appointment $appointment, ?Carbon $now = null): bool
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $today = ($now ?? Carbon::now($tz))->copy()->timezone($tz)->startOfDay();

        if ($appointment->status !== AppointmentStatus::Confirmed) {
            return false;
        }

        if ($appointment->checked_in_at !== null || $appointment->consultation_completed_at !== null) {
            return false;
        }

        $completedConsultation = $appointment->relationLoaded('consultation')
            ? ($appointment->consultation?->completed_at !== null)
            : $appointment->consultation()->whereNotNull('completed_at')->exists();

        if ($completedConsultation) {
            return false;
        }

        $appointmentDate = Carbon::parse($appointment->appointment_date->format('Y-m-d'), $tz)->startOfDay();

        return $appointmentDate->lt($today);
    }

    /**
     * Validate check-in eligibility using the application's configured timezone.
     *
     * @return array{eligible: bool, reason: string|null, check_in_type: string|null, requires_late_confirmation: bool, warning_message: string|null}
     */
    public function validateEligibility(Appointment $appointment, ?Carbon $now = null): array
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $current = ($now ?? Carbon::now($tz))->copy()->timezone($tz);
        $today = $current->copy()->startOfDay();

        if ($appointment->status === AppointmentStatus::Cancelled) {
            return $this->ineligible('Cancelled appointments cannot be checked in.');
        }

        if ($appointment->status === AppointmentStatus::Rejected) {
            return $this->ineligible('Rejected appointments cannot be checked in.');
        }

        if ($appointment->status === AppointmentStatus::Completed
            || $appointment->consultation_completed_at !== null
            || $appointment->consultation()->whereNotNull('completed_at')->exists()) {
            return $this->ineligible('Completed consultations cannot be checked in.');
        }

        if ($appointment->status === AppointmentStatus::CheckedIn || $appointment->checked_in_at !== null) {
            return $this->ineligible('Patient has already been checked in for this appointment.');
        }

        if ($appointment->status === AppointmentStatus::NoShow) {
            return $this->ineligible('No Show appointments cannot be checked in directly. Please reschedule the appointment.');
        }

        if ($appointment->status !== AppointmentStatus::Confirmed) {
            return $this->ineligible('Only confirmed appointments can be checked in.');
        }

        $appointmentDate = Carbon::parse($appointment->appointment_date->format('Y-m-d'), $tz)->startOfDay();

        if ($appointmentDate->lt($today)) {
            return $this->ineligible('Previous-day appointments cannot be checked in and are classified as No Show.');
        }

        if ($appointmentDate->gt($today)) {
            return $this->ineligible('Patients can only be checked in on the scheduled appointment date.');
        }

        $scheduledStart = Carbon::parse(
            $appointmentDate->format('Y-m-d').' '.$appointment->start_time,
            $tz
        );

        if ($current->lte($scheduledStart)) {
            return [
                'eligible' => true,
                'reason' => null,
                'check_in_type' => 'on_time',
                'requires_late_confirmation' => false,
                'warning_message' => null,
            ];
        }

        return [
            'eligible' => true,
            'reason' => null,
            'check_in_type' => 'late',
            'requires_late_confirmation' => true,
            'warning_message' => self::LATE_CHECK_IN_WARNING,
        ];
    }

    /**
     * Perform atomic check-in for an appointment inside a database transaction with row locking.
     *
     * @return array{requires_confirmation: bool, check_in_type: string|null, warning_message: string|null, appointment: Appointment}
     */
    public function checkIn(
        int $appointmentId,
        ?User $actor,
        bool $confirmLate = false,
        ?string $remarks = null
    ): array {
        return DB::transaction(function () use ($appointmentId, $actor, $confirmLate, $remarks) {
            /** @var Appointment $appointment */
            $appointment = Appointment::whereKey($appointmentId)->lockForUpdate()->firstOrFail();

            $eligibility = $this->validateEligibility($appointment);

            if (! $eligibility['eligible']) {
                throw ValidationException::withMessages([
                    'appointment' => [$eligibility['reason']],
                ]);
            }

            if ($eligibility['requires_late_confirmation'] && ! $confirmLate) {
                return [
                    'requires_confirmation' => true,
                    'check_in_type' => 'late',
                    'warning_message' => $eligibility['warning_message'],
                    'appointment' => $appointment,
                ];
            }

            $cleanRemarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null;

            $this->statusService->transition(
                $appointment,
                AppointmentStatus::CheckedIn,
                $cleanRemarks
            );

            $appointment->update([
                'checked_in_at' => now(),
                'checked_in_by' => $actor?->id,
                'check_in_type' => $eligibility['check_in_type'],
                'check_in_remarks' => $cleanRemarks,
            ]);

            return [
                'requires_confirmation' => false,
                'check_in_type' => $eligibility['check_in_type'],
                'warning_message' => null,
                'appointment' => $appointment->fresh(['checkedInBy:id,name']),
            ];
        });
    }

    /**
     * @return array{eligible: false, reason: string, check_in_type: null, requires_late_confirmation: false, warning_message: null}
     */
    private function ineligible(string $reason): array
    {
        return [
            'eligible' => false,
            'reason' => $reason,
            'check_in_type' => null,
            'requires_late_confirmation' => false,
            'warning_message' => null,
        ];
    }
}
