<?php

namespace App\Services;

use App\Models\Patient;
use Carbon\Carbon;

class PatientService
{
    /**
     * Find an existing patient by mobile number or create a new one.
     *
     * @param array{
     *     name: string,
     *     mobile_number: string,
     *     alternate_contact_number?: string|null,
     *     email?: string|null,
     *     file_number?: string|null,
     *     notes?: string|null,
     * } $data
     */
    public function findOrCreate(array $data): Patient
    {
        /** @var Patient|null $existing */
        $existing = Patient::where('mobile_number', $data['mobile_number'])->first();

        if ($existing) {
            return $existing;
        }

        return Patient::create($data);
    }

    /**
     * Generate the next unique patient file number (e.g. FILE-1008).
     */
    public function generateNextFileNumber(): string
    {
        // Find existing FILE- records and extract the maximum integer suffix in PHP for 100% DB-agnostic safety
        $allFileNumbers = Patient::query()
            ->whereNotNull('file_number')
            ->where('file_number', 'LIKE', 'FILE-%')
            ->pluck('file_number');

        $maxNum = 1000;
        foreach ($allFileNumbers as $fn) {
            if (preg_match('/^FILE-(\d+)$/', $fn, $matches)) {
                $num = (int) $matches[1];
                if ($num > $maxNum) {
                    $maxNum = $num;
                }
            }
        }

        $nextNumber = $maxNum + 1;

        // Ensure collision safety
        while (Patient::where('file_number', "FILE-{$nextNumber}")->exists()) {
            $nextNumber++;
        }

        return "FILE-{$nextNumber}";
    }

    /**
     * Create a new patient.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Patient
    {
        if (empty($data['file_number'])) {
            $data['file_number'] = $this->generateNextFileNumber();
        }

        if (empty($data['registration_date'])) {
            $data['registration_date'] = now()->toDateString();
        }

        if (! empty($data['date_of_birth']) && ! array_key_exists('age', $data)) {
            $data['age'] = Carbon::parse($data['date_of_birth'])->age;
        }

        return Patient::create($data);
    }

    /**
     * Update an existing patient.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Patient $patient, array $data): Patient
    {
        if (! empty($data['date_of_birth']) && ! array_key_exists('age', $data)) {
            $data['age'] = Carbon::parse($data['date_of_birth'])->age;
        }

        $patient->update($data);

        return $patient->fresh();
    }
}
