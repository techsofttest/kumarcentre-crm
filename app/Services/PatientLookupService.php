<?php

namespace App\Services;

use App\Models\Patient;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PatientLookupService
{
    /**
     * Normalize a mobile number to a digits-only string for comparison.
     * Strips non-digit characters while preserving variable length.
     */
    public function normalizeMobile(string $raw): string
    {
        return preg_replace('/\D/', '', $raw) ?? '';
    }

    /**
     * Find patients by file number (exact) or mobile number (normalized & legacy bare match).
     * Returns a Collection; callers decide what to do with 0, 1, or many results.
     *
     * @return Collection<int, Patient>
     */
    public function findByIdentifier(string $identifier): Collection
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return new Collection;
        }

        $candidates = PhoneNumber::candidateMatches($identifier);

        return Patient::query()
            ->where(function ($q) use ($identifier, $candidates) {
                // Exact file-number match
                $q->where('file_number', $identifier);

                // Mobile match across normalized (+91...) and legacy bare numbers
                if ($candidates !== []) {
                    $q->orWhereIn('mobile_number', $candidates);
                }
            })
            ->limit(10)
            ->get();
    }

    /**
     * Search patients by mobile number with partial/contains matching.
     *
     * @return Collection<int, Patient>
     */
    public function searchByMobile(string $query): Collection
    {
        $raw = trim($query);
        $parts = str_starts_with($raw, '+')
            ? PhoneNumber::extractParts($raw)
            : ['country_code' => PhoneNumber::DEFAULT_COUNTRY_CODE, 'national_number' => $this->normalizeMobile($raw)];

        $digits = $parts['national_number'];

        if ($digits === '') {
            return new Collection;
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        return Patient::query()
            ->where(function ($q) use ($digits, $isSqlite) {
                if ($isSqlite) {
                    $q->where('mobile_number', 'LIKE', "%{$digits}%")
                        ->orWhere('alternate_contact_number', 'LIKE', "%{$digits}%");
                } else {
                    $cleanMobile = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile_number, ''), ' ', ''), '-', ''), '(', ''), ')', '')";
                    $cleanAlt = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(alternate_contact_number, ''), ' ', ''), '-', ''), '(', ''), ')', '')";

                    $q->whereRaw("{$cleanMobile} LIKE ?", ["%{$digits}%"])
                        ->orWhereRaw("{$cleanAlt} LIKE ?", ["%{$digits}%"]);
                }
            })
            ->limit(10)
            ->get();
    }

    /**
     * Search patients by file number with exact preference and partial matching.
     *
     * @return Collection<int, Patient>
     */
    public function searchByFileNumber(string $query): Collection
    {
        $fileNumber = trim($query);

        if ($fileNumber === '') {
            return new Collection;
        }

        return Patient::query()
            ->where('file_number', $fileNumber)
            ->orWhere('file_number', 'LIKE', "%{$fileNumber}%")
            ->orderByRaw('CASE WHEN file_number = ? THEN 0 ELSE 1 END', [$fileNumber])
            ->limit(10)
            ->get();
    }

    /**
     * Check if a file number is already taken by another patient.
     */
    public function fileNumberExists(string $fileNumber, ?int $excludePatientId = null): bool
    {
        return Patient::query()
            ->where('file_number', $fileNumber)
            ->when($excludePatientId, fn ($q) => $q->where('id', '!=', $excludePatientId))
            ->exists();
    }

    /**
     * Find possible duplicate patients by mobile number (supports normalized +91... and legacy bare records).
     *
     * @return Collection<int, Patient>
     */
    public function findByMobile(string $mobile, ?int $excludePatientId = null, ?string $countryCode = null): Collection
    {
        $candidates = PhoneNumber::candidateMatches($mobile, $countryCode);

        if ($candidates === []) {
            return new Collection;
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        return Patient::query()
            ->where(function ($q) use ($candidates, $isSqlite) {
                $q->whereIn('mobile_number', $candidates);

                if (! $isSqlite) {
                    $cleanMobile = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile_number, ''), ' ', ''), '-', ''), '(', ''), ')', '')";
                    $placeholders = implode(', ', array_fill(0, count($candidates), '?'));
                    $q->orWhereRaw("{$cleanMobile} IN ({$placeholders})", $candidates);
                }
            })
            ->when($excludePatientId, fn ($q) => $q->where('id', '!=', $excludePatientId))
            ->limit(10)
            ->get();
    }
}
