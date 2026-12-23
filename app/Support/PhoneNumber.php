<?php

namespace App\Support;

use InvalidArgumentException;

final class PhoneNumber
{
    public const DEFAULT_COUNTRY_CODE = '+91';

    /**
     * Extensible registry of supported country dialing codes.
     *
     * @var array<int, array{code: string, label: string}>
     */
    public const SUPPORTED_COUNTRY_CODES = [
        ['code' => '+91', 'label' => 'India (+91)'],
    ];

    public const MAX_STORED_LENGTH = 20;

    /**
     * Return list of supported country code strings.
     *
     * @return array<int, string>
     */
    public static function supportedCodes(): array
    {
        return array_column(self::SUPPORTED_COUNTRY_CODES, 'code');
    }

    public static function isValidCountryCode(?string $countryCode): bool
    {
        if ($countryCode === null || trim($countryCode) === '') {
            return false;
        }

        return in_array(trim($countryCode), self::supportedCodes(), true);
    }

    /**
     * Resolve a country code, falling back to DEFAULT_COUNTRY_CODE when omitted.
     */
    public static function resolveCountryCode(?string $countryCode = null): string
    {
        $trimmed = trim((string) $countryCode);

        if ($trimmed === '') {
            return self::DEFAULT_COUNTRY_CODE;
        }

        if (! self::isValidCountryCode($trimmed)) {
            throw new InvalidArgumentException("Unsupported country code: {$trimmed}");
        }

        return $trimmed;
    }

    /**
     * Validate and normalize a phone number into "<country_code><digits>" (e.g. "+919876543210").
     * Avoids double-prefixing when the input already starts with "+".
     */
    public static function normalize(?string $number, ?string $countryCode = null): ?string
    {
        if ($number === null) {
            return null;
        }

        $trimmed = trim($number);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '+')) {
            if (! preg_match('/^\+\d+$/', $trimmed)) {
                throw new InvalidArgumentException('Phone number must contain digits only.');
            }

            if (strlen($trimmed) > self::MAX_STORED_LENGTH) {
                throw new InvalidArgumentException('Phone number exceeds maximum length.');
            }

            return $trimmed;
        }

        if (! preg_match('/^\d+$/', $trimmed)) {
            throw new InvalidArgumentException('Phone number must contain digits only.');
        }

        $resolvedCode = self::resolveCountryCode($countryCode);
        $combined = $resolvedCode.$trimmed;

        if (strlen($combined) > self::MAX_STORED_LENGTH) {
            throw new InvalidArgumentException('Phone number exceeds maximum length.');
        }

        return $combined;
    }

    /**
     * Split a stored or raw phone number into country_code and numeric national_number.
     *
     * @return array{country_code: string, national_number: string}
     */
    public static function extractParts(?string $stored, string $defaultCountryCode = self::DEFAULT_COUNTRY_CODE): array
    {
        $trimmed = trim((string) $stored);
        if ($trimmed === '') {
            return [
                'country_code' => $defaultCountryCode,
                'national_number' => '',
            ];
        }

        if (str_starts_with($trimmed, '+')) {
            $codes = self::supportedCodes();
            usort($codes, fn (string $a, string $b) => strlen($b) <=> strlen($a));

            foreach ($codes as $code) {
                if (str_starts_with($trimmed, $code)) {
                    $national = preg_replace('/\D/', '', substr($trimmed, strlen($code))) ?? '';

                    return [
                        'country_code' => $code,
                        'national_number' => $national,
                    ];
                }
            }
        }

        return [
            'country_code' => $defaultCountryCode,
            'national_number' => preg_replace('/\D/', '', $trimmed) ?? '',
        ];
    }

    /**
     * Build candidate exact values for matching normalized and legacy unprefixed records.
     *
     * @return array<int, string>
     */
    public static function candidateMatches(string $raw, ?string $countryCode = null): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }

        $resolvedCode = self::resolveCountryCode($countryCode);
        $candidates = [];

        if (str_starts_with($trimmed, '+')) {
            $digitsAfterPlus = preg_replace('/\D/', '', substr($trimmed, 1)) ?? '';
            if ($digitsAfterPlus === '') {
                return [];
            }

            $full = '+'.$digitsAfterPlus;
            $candidates[] = $full;

            $parts = self::extractParts($full, $resolvedCode);
            if ($parts['national_number'] !== '') {
                $candidates[] = $parts['national_number'];
            }
        } else {
            $digits = preg_replace('/\D/', '', $trimmed) ?? '';
            if ($digits === '') {
                return [];
            }

            $candidates[] = $resolvedCode.$digits;
            $candidates[] = $digits;
        }

        return array_values(array_unique(array_filter($candidates)));
    }
}
