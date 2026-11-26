<?php

namespace App\Enums;

enum PhysioBillingType: string
{
    case PerSession = 'per_session';
    case Package = 'package';

    public function label(): string
    {
        return match ($this) {
            self::PerSession => 'Per Session',
            self::Package => 'Fixed Package',
        };
    }
}
