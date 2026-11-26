<?php

namespace App\Enums;

enum ReminderResponse: string
{
    case AwaitingResponse = 'awaiting_response';
    case Yes = 'yes';
    case No = 'no';
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingResponse => 'Awaiting Response',
            self::Yes => 'Yes',
            self::No => 'No',
            self::NotApplicable => 'Not Applicable',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::AwaitingResponse => 'warning',
            self::Yes => 'success',
            self::No => 'danger',
            self::NotApplicable => 'gray',
        };
    }
}
