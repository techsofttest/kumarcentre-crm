<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case PendingConfirmation = 'pending_confirmation';
    case Confirmed = 'confirmed';
    case CheckedIn = 'checked_in';
    case InConsultation = 'in_consultation';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::PendingConfirmation => 'Pending Confirmation',
            self::Confirmed => 'Confirmed',
            self::CheckedIn => 'Checked In',
            self::InConsultation => 'In Consultation',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::Rejected => 'Rejected',
            self::NoShow => 'No Show',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PendingConfirmation => 'warning',
            self::Confirmed => 'info',
            self::CheckedIn => 'primary',
            self::InConsultation => 'warning',
            self::Completed => 'success',
            self::Cancelled, self::Rejected, self::NoShow => 'danger',
        };
    }

    /**
     * Statuses that block a doctor's availability slot.
     */
    public static function blockingStatuses(): array
    {
        return [
            self::PendingConfirmation,
            self::Confirmed,
            self::CheckedIn,
            self::InConsultation,
        ];
    }

    /**
     * Allowed next statuses from this status.
     *
     * @return AppointmentStatus[]
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingConfirmation => [self::Confirmed, self::Rejected, self::Cancelled],
            self::Confirmed => [self::CheckedIn, self::Completed, self::Cancelled, self::NoShow, self::PendingConfirmation],
            self::CheckedIn => [self::InConsultation, self::Completed, self::Cancelled, self::NoShow],
            self::InConsultation => [self::Completed, self::Cancelled],
            self::Completed => [],
            self::Cancelled => [],
            self::Rejected => [],
            self::NoShow => [self::Confirmed],
        };
    }

    public function canTransitionTo(AppointmentStatus $next): bool
    {
        return in_array($next, $this->allowedTransitions(), strict: true);
    }
}
