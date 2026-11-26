<?php

namespace App\Enums;

enum PhysioAppointmentStatus: string
{
    case Scheduled = 'scheduled';
    case CheckedIn = 'checked_in';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => 'Scheduled',
            self::CheckedIn => 'Checked In',
            self::InProgress => 'In Progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::NoShow => 'No Show',
        };
    }

    /**
     * Statuses that block overlapping time slots.
     *
     * @return array<int, string>
     */
    public static function blockingValues(): array
    {
        return [
            self::Scheduled->value,
            self::CheckedIn->value,
            self::InProgress->value,
        ];
    }
}
