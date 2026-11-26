<?php

namespace App\Enums;

enum AppointmentType: string
{
    case NewRegistration = 'new_registration';
    case ReviewConsultation = 'review_consultation';
    case Procedure = 'procedure';

    public function label(): string
    {
        return match ($this) {
            self::NewRegistration => 'New Registration',
            self::ReviewConsultation => 'Review Consultation',
            self::Procedure => 'Procedure',
        };
    }

    public function requiresFileNumber(): bool
    {
        return match ($this) {
            self::NewRegistration => false,
            self::ReviewConsultation => true,
            self::Procedure => true,
        };
    }
}
