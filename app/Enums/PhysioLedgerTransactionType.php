<?php

namespace App\Enums;

enum PhysioLedgerTransactionType: string
{
    case PackageCharge = 'package_charge';
    case SessionCharge = 'session_charge';
    case PaymentReceived = 'payment_received';
    case AdvanceCredit = 'advance_credit';
    case Discount = 'discount';
    case Adjustment = 'adjustment';
    case Refund = 'refund';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::PackageCharge => 'Package Charge',
            self::SessionCharge => 'Session Charge',
            self::PaymentReceived => 'Payment Received',
            self::AdvanceCredit => 'Advance Credit',
            self::Discount => 'Discount Applied',
            self::Adjustment => 'Financial Adjustment',
            self::Refund => 'Patient Refund',
            self::Reversal => 'Transaction Reversal',
        };
    }

    public function isCharge(): bool
    {
        return in_array($this, [self::PackageCharge, self::SessionCharge], true);
    }

    public function isPaymentOrCredit(): bool
    {
        return in_array($this, [self::PaymentReceived, self::AdvanceCredit], true);
    }
}
