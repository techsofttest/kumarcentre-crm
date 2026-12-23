<?php

namespace App\Enums;

enum AppointmentPaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case NotRequired = 'not_required';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Paid => 'Paid',
            self::NotRequired => 'Not Required',
        };
    }
}
