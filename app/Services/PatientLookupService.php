<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PatientLookupService
{
    /**
     * Normalize a mobile number to a digits-only string for comparison.
     * Strips spaces, hyphens, parentheses and an optional leading + sign.
     * Strips a leading country code when the number is longer than 10 digits,
     * keeping the last 10 digits (the local subscriber number) for matching.
     *
     * We deliberately do NOT enforce a single country code because family
     * members may share a number and numbers from different countries may be
     * registered. The last-10-digit strategy gives reliable partial matches
     * without assuming a specific prefix.
     */
    public function normalizeMobile(string $raw): string
    {
        // Strip everything except digits
        $digits = preg_replace('/\D/', '', $raw);

        // If longer than 10 digits, drop leading digits to get the last 10
        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }

        return $digits;
    }

    /**
     * Find patients by file number (exact) or mobile number (normalized tail match).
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

        $normalized = $this->normalizeMobile($identifier);
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        return Patient::query()
            ->where(function ($q) use ($identifier, $normalized, $isSqlite) {
                // Exact file-number match
                $q->where('file_number', $identifier);

                // Mobile tail match: last N digits of stored number match tail of input
                if ($normalized !== '') {
                    if ($isSqlite) {
                        $q->orWhere('mobile_number', 'LIKE', "%{$normalized}");
                    } else {
                        $cleanMobile = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile_number, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
                        $q->orWhereRaw(
                            "RIGHT({$cleanMobile}, ?) = ?",
                            [strlen($normalized), $normalized]
                        );
                    }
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
        $digits = preg_replace('/\D/', '', $raw);

        if ($digits === '') {
            return new Collection;
        }

        return Patient::query()
            ->where(function ($q) use ($digits) {
                $cleanMobile = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile_number, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
                $cleanAlt = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(alternate_contact_number, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";

                $q->whereRaw("{$cleanMobile} LIKE ?", ["%{$digits}%"])
                    ->orWhereRaw("{$cleanAlt} LIKE ?", ["%{$digits}%"]);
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
     * Find possible duplicate patients by mobile number.
     *
     * @return Collection<int, Patient>
     */
    public function findByMobile(string $mobile, ?int $excludePatientId = null): Collection
    {
        $normalized = $this->normalizeMobile($mobile);

        if ($normalized === '') {
            return new Collection;
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        return Patient::query()
            ->when($isSqlite, function ($q) use ($normalized) {
                $q->where('mobile_number', 'LIKE', "%{$normalized}");
            }, function ($q) use ($normalized) {
                $cleanMobile = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile_number, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
                $q->whereRaw(
                    "RIGHT({$cleanMobile}, ?) = ?",
                    [strlen($normalized), $normalized]
                );
            })
            ->when($excludePatientId, fn ($q) => $q->where('id', '!=', $excludePatientId))
            ->limit(5)
            ->get();
    }
}
