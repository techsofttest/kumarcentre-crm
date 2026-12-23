<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidPhoneNumber implements ValidationRule
{
    public function __construct(
        private readonly ?string $countryCode = null
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) && ! is_numeric($value)) {
            $fail('The :attribute must contain digits only.');

            return;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return;
        }

        if ($this->countryCode !== null && trim($this->countryCode) !== '' && ! PhoneNumber::isValidCountryCode($this->countryCode)) {
            $fail('The selected country code is invalid.');

            return;
        }

        if (str_starts_with($trimmed, '+')) {
            if (! preg_match('/^\+\d+$/', $trimmed)) {
                $fail('The :attribute must contain digits only.');

                return;
            }

            $parts = PhoneNumber::extractParts($trimmed);
            if ($parts['national_number'] === '') {
                $fail('The :attribute must include at least one digit.');

                return;
            }

            if (strlen($trimmed) > PhoneNumber::MAX_STORED_LENGTH) {
                $fail('The :attribute may not be greater than '.PhoneNumber::MAX_STORED_LENGTH.' characters.');
            }

            return;
        }

        if (! preg_match('/^\d+$/', $trimmed)) {
            $fail('The :attribute must contain digits only.');

            return;
        }

        $resolvedCode = PhoneNumber::resolveCountryCode($this->countryCode);
        if (strlen($resolvedCode.$trimmed) > PhoneNumber::MAX_STORED_LENGTH) {
            $fail('The :attribute may not be greater than '.(PhoneNumber::MAX_STORED_LENGTH - strlen($resolvedCode)).' digits.');
        }
    }
}
