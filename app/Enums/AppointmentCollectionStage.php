<?php

namespace App\Enums;

enum AppointmentCollectionStage: string
{
    case Booking = 'booking';
    case CheckIn = 'check_in';

    public function label(): string
    {
        return match ($this) {
            self::Booking => 'Booking',
            self::CheckIn => 'Check-in',
        };
    }
}
