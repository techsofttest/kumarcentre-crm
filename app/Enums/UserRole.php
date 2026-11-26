<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Receptionist = 'receptionist';
    case Physiotherapist = 'physiotherapist';
    case Doctor = 'doctor';
    case ContentManager = 'content_manager';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrator',
            self::Receptionist => 'Receptionist',
            self::Physiotherapist => 'Physiotherapist',
            self::Doctor => 'Doctor',
            self::ContentManager => 'Content Manager',
        };
    }

    public function isClinicalStaff(): bool
    {
        return in_array($this, [self::Receptionist, self::Physiotherapist, self::Doctor, self::Admin], true);
    }

    public function canAccessFilament(): bool
    {
        return in_array($this, [self::Admin, self::ContentManager], true);
    }
}
