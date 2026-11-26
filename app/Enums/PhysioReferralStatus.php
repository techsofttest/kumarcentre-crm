<?php

namespace App\Enums;

enum PhysioReferralStatus: string
{
    case AwaitingBilling = 'awaiting_billing';
    case New = 'new';
    case InProgress = 'in_progress';
    case TreatmentCompleted = 'treatment_completed';
    case Closed = 'closed';
    case Cancelled = 'cancelled';
    case Pending = 'pending'; // Legacy compatibility

    public function label(): string
    {
        return match ($this) {
            self::AwaitingBilling => 'Awaiting Billing',
            self::New, self::Pending => 'New Referral',
            self::InProgress => 'In Progress',
            self::TreatmentCompleted => 'Treatment Completed',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::AwaitingBilling => 'amber',
            self::New, self::Pending => 'amber',
            self::InProgress => 'blue',
            self::TreatmentCompleted => 'emerald',
            self::Closed => 'zinc',
            self::Cancelled => 'red',
        };
    }
}
