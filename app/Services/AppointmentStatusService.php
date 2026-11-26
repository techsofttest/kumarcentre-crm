<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentStatusHistory;
use Illuminate\Support\Facades\Auth;

class AppointmentStatusService
{
    /**
     * Transition an appointment to a new status and record history.
     */
    public function transition(
        Appointment $appointment,
        AppointmentStatus $newStatus,
        ?string $reason = null
    ): void {
        $fromStatus = $appointment->status;

        if (! $fromStatus->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException(
                "Cannot transition appointment from [{$fromStatus->value}] to [{$newStatus->value}]."
            );
        }

        $updates = ['status' => $newStatus->value];
        $userId = Auth::id();

        match ($newStatus) {
            AppointmentStatus::Confirmed => $updates += [
                'confirmed_by' => $userId,
                'confirmed_at' => now(),
            ],
            AppointmentStatus::Cancelled => $updates += [
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ],
            AppointmentStatus::Rejected => $updates += [
                'rejection_reason' => $reason,
            ],
            AppointmentStatus::Completed => $updates += [
                'completed_at' => now(),
            ],
            default => [],
        };

        $appointment->update($updates);

        AppointmentStatusHistory::create([
            'appointment_id' => $appointment->id,
            'from_status' => $fromStatus->value,
            'to_status' => $newStatus->value,
            'changed_by' => $userId,
            'reason' => $reason,
        ]);
    }
}
