<?php

namespace App\Enums;

enum ScheduleExceptionType: string
{
    case Leave = 'leave';
    case PublicHoliday = 'public_holiday';
    case BlockedDate = 'blocked_date';
    case BlockedPeriod = 'blocked_period';
    case AdditionalHours = 'additional_hours';

    public function label(): string
    {
        return match ($this) {
            self::Leave => 'Doctor Leave',
            self::PublicHoliday => 'Public Holiday',
            self::BlockedDate => 'Blocked Date',
            self::BlockedPeriod => 'Blocked Period',
            self::AdditionalHours => 'Additional Working Hours',
        };
    }

    public function isFullDayByDefault(): bool
    {
        return match ($this) {
            self::Leave, self::PublicHoliday, self::BlockedDate => true,
            self::BlockedPeriod, self::AdditionalHours => false,
        };
    }
}
