<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Card = 'card';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Upi => 'UPI / QR',
            self::Card => 'Credit / Debit Card',
            self::BankTransfer => 'Bank Transfer / NEFT',
            self::Other => 'Other',
        };
    }
}
