<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentType;
use App\Http\Controllers\Controller;
use App\Models\ClinicWorkingDay;
use App\Models\Doctor;
use App\Models\Patient;
use App\Rules\ValidPhoneNumber;
use App\Services\AppointmentAvailabilityService;
use App\Services\AppointmentService;
use App\Services\DoctorScheduleService;
use App\Services\PatientLookupService;
use App\Services\PatientService;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PublicBookingController extends Controller
{
    public function __construct(
        private readonly DoctorScheduleService $scheduleService,
        private readonly AppointmentAvailabilityService $availabilityService,
        private readonly PatientLookupService $patientLookupService,
        private readonly PatientService $patientService,
        private readonly AppointmentService $appointmentService
    ) {}

    /**
     * Get active doctors available for online public booking.
     */
    public function doctors(): JsonResponse
    {
        $doctors = Doctor::where('is_active', true)
            ->where('show_on_public_booking', true)
            ->with(['specialization:id,name'])
            ->orderBy('id')
            ->get(['id', 'specialization_id', 'name', 'profile_photo', 'public_profile_description', 'default_appointment_duration']);

        $workingDays = ClinicWorkingDay::with('sessions')
            ->where('is_working', true)
            ->orderBy('day_of_week')
            ->get();

        $workingDayNumbers = $workingDays
            ->map(fn (ClinicWorkingDay $day) => $day->day_of_week?->value ?? (int) $day->day_of_week)
            ->values()
            ->all();

        return response()->json([
            'data' => $doctors->map(fn (Doctor $doc) => [
                'id' => $doc->id,
                'name' => $doc->name,
                'specialization' => $doc->specialization?->name,
                'profile_photo' => $this->resolvePhotoUrl($doc->profile_photo),
                'description' => $doc->public_profile_description,
                'slot_duration' => $doc->default_appointment_duration,
                'working_days' => $workingDayNumbers,
            ]),
            'working_days' => $workingDayNumbers,
        ]);
    }

    /**
     * Calculate and return available time slots for a given doctor on a specific date.
     */
    public function slots(Request $request, int $doctorId): JsonResponse
    {
        $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'appointment_type' => ['nullable', 'string'],
        ]);

        $doctor = Doctor::where('is_active', true)
            ->where('show_on_public_booking', true)
            ->findOrFail($doctorId);

        $date = Carbon::parse($request->query('date'));
        $appointmentType = $request->query('appointment_type');

        $status = $this->availabilityService->getDateAvailabilityStatus($doctor, $date);

        if (! $status['available']) {
            return response()->json([
                'date' => $date->toDateString(),
                'doctor_id' => $doctor->id,
                'doctor_name' => $doctor->name,
                'slots' => [],
                'is_date_available' => false,
                'message' => $status['reason'] ?? 'Doctor is not available on this date.',
                'exclusion' => $status['exclusion'] ?? null,
            ]);
        }

        $slots = $this->availabilityService->getSlotsForDate($doctor, $date, $appointmentType);

        if (empty($slots)) {
            return response()->json([
                'date' => $date->toDateString(),
                'doctor_id' => $doctor->id,
                'doctor_name' => $doctor->name,
                'slots' => [],
                'is_date_available' => false,
                'message' => 'No appointment slots are available on this date.',
            ]);
        }

        return response()->json([
            'date' => $date->toDateString(),
            'doctor_id' => $doctor->id,
            'doctor_name' => $doctor->name,
            'is_date_available' => true,
            'slots' => $slots,
        ]);
    }

    /**
     * Validate an existing patient file number.
     */
    public function verifyFileNumber(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file_number' => ['required', 'string'],
        ]);

        $patient = Patient::where('file_number', trim($validated['file_number']))->first();

        if (! $patient) {
            return response()->json([
                'valid' => false,
                'message' => 'No patient record found matching this file number.',
            ], 404);
        }

        return response()->json([
            'valid' => true,
            'patient' => [
                'name' => $patient->name,
                'mobile_number' => $patient->mobile_number,
                'file_number' => $patient->file_number,
            ],
        ]);
    }

    /**
     * Lookup an existing patient by mobile number or file number for public booking.
     */
    public function lookupPatient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['mobile', 'file_number'])],
            'country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'query' => [
                'required',
                'string',
                'max:50',
                ...($request->input('type') === 'mobile'
                    ? [new ValidPhoneNumber($request->input('country_code'))]
                    : []),
            ],
        ]);

        $query = trim($validated['query']);

        if ($validated['type'] === 'file_number') {
            $patient = Patient::where('file_number', $query)->first();

            if (! $patient) {
                return response()->json([
                    'valid' => false,
                    'multiple' => false,
                    'message' => 'No patient record found matching this file number.',
                ], 404);
            }

            return response()->json([
                'valid' => true,
                'patient' => $this->serializePublicLookupPatient($patient),
            ]);
        }

        $normalized = PhoneNumber::normalize($query, $validated['country_code'] ?? null);
        $matches = $this->patientLookupService->findByMobile(
            $normalized ?? $query,
            countryCode: $validated['country_code'] ?? null
        );

        if ($matches->isEmpty()) {
            return response()->json([
                'valid' => false,
                'multiple' => false,
                'message' => 'No patient record found matching this mobile number.',
            ], 404);
        }

        if ($matches->count() > 1) {
            return response()->json([
                'valid' => false,
                'multiple' => true,
                'message' => 'Multiple patient records are linked to this mobile number. Please enter your patient file number to identify your record.',
            ], 409);
        }

        return response()->json([
            'valid' => true,
            'patient' => $this->serializePublicLookupPatient($matches->first()),
        ]);
    }

    /**
     * Store a public booking request (defaults to pending_confirmation).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'mobile_number' => ['required', 'string', new ValidPhoneNumber($request->input('country_code'))],
            'alternate_country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'alternate_contact_number' => ['nullable', 'string', new ValidPhoneNumber($request->input('alternate_country_code'))],
            'email' => ['nullable', 'email', 'max:255'],
            'gender' => ['nullable', 'string', Rule::in(['M', 'F', 'O', 'Male', 'Female', 'Other'])],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'appointment_type' => ['required', Rule::enum(AppointmentType::class)],
            'file_number' => ['nullable', 'string', 'max:50'],
            'doctor_id' => ['required', 'integer', 'exists:doctors,id'],
            'appointment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'string'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $normalizedMobile = PhoneNumber::normalize($validated['mobile_number'], $validated['country_code'] ?? null);
        $normalizedAlternate = PhoneNumber::normalize($validated['alternate_contact_number'] ?? null, $validated['alternate_country_code'] ?? null);

        $doctor = Doctor::where('is_active', true)
            ->where('show_on_public_booking', true)
            ->find($validated['doctor_id']);

        if (! $doctor) {
            throw ValidationException::withMessages([
                'doctor_id' => ['The selected doctor is not available for online booking.'],
            ]);
        }

        $appointmentType = AppointmentType::from($validated['appointment_type']);
        $normalizedGender = $this->normalizeGender($validated['gender'] ?? null);

        // Enforce SRS business rule: file number mandatory for Review and Procedure
        if ($appointmentType->requiresFileNumber()) {
            if (empty($validated['file_number'])) {
                throw ValidationException::withMessages([
                    'file_number' => ['A valid patient file number is required for '.$appointmentType->label().'.'],
                ]);
            }

            $patient = Patient::where('file_number', trim($validated['file_number']))->first();
            if (! $patient) {
                throw ValidationException::withMessages([
                    'file_number' => ['Patient file number not found in our records.'],
                ]);
            }
        } else {
            // New Registration: match existing patient by normalized mobile + name, or create via PatientService
            $nameTrimmed = trim($validated['name']);
            $matches = $this->patientLookupService->findByMobile(
                $normalizedMobile ?? $validated['mobile_number'],
                countryCode: $validated['country_code'] ?? null
            );
            $patient = $matches->first(
                fn (Patient $p) => strcasecmp(trim($p->name), $nameTrimmed) === 0
            );

            if ($patient) {
                $updates = [];
                if (empty($patient->file_number)) {
                    $updates['file_number'] = $this->patientService->generateNextFileNumber();
                }
                if (empty($patient->alternate_contact_number) && $normalizedAlternate !== null) {
                    $updates['alternate_contact_number'] = $normalizedAlternate;
                }
                if (empty($patient->email) && ! empty($validated['email'])) {
                    $updates['email'] = trim($validated['email']);
                }
                if (empty($patient->date_of_birth) && ! empty($validated['date_of_birth'])) {
                    $updates['date_of_birth'] = $validated['date_of_birth'];
                }
                if (empty($patient->gender) && $normalizedGender !== null) {
                    $updates['gender'] = $normalizedGender;
                }
                if ($updates !== []) {
                    $patient = $this->patientService->update($patient, $updates);
                }
            } else {
                $patient = $this->patientService->create([
                    'name' => $nameTrimmed,
                    'mobile_number' => $normalizedMobile,
                    'alternate_contact_number' => $normalizedAlternate,
                    'email' => ! empty($validated['email']) ? trim($validated['email']) : null,
                    'date_of_birth' => $validated['date_of_birth'] ?? null,
                    'gender' => $normalizedGender,
                ]);
            }
        }

        $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');
        $duration = $this->availabilityService->getAppointmentDuration($doctor, $appointmentType);
        $endTime = Carbon::parse($startTime)->addMinutes($duration)->format('H:i:s');

        try {
            $appointment = $this->appointmentService->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'appointment_type' => $appointmentType->value,
                'appointment_date' => $validated['appointment_date'],
                'start_time' => $startTime,
                'end_time' => $endTime,
                'patient_notes' => ! empty($validated['notes']) ? trim($validated['notes']) : null,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Your appointment request has been submitted and is awaiting confirmation from our reception team.',
            'reference' => $appointment->reference,
            'status' => $appointment->status->value,
            'status_label' => $appointment->status->label(),
            'appointment' => [
                'reference' => $appointment->reference,
                'doctor' => $doctor->name,
                'date' => $appointment->appointment_date->format('Y-m-d'),
                'start_time' => Carbon::parse($appointment->start_time)->format('h:i A'),
                'type' => $appointmentType->label(),
                'patient_name' => $patient->name,
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePublicLookupPatient(Patient $patient): array
    {
        return [
            'name' => $patient->name,
            'file_number' => $patient->file_number,
            'mobile_number' => $patient->mobile_number,
            'alternate_contact_number' => $patient->alternate_contact_number,
            'gender' => $patient->gender,
            'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
            'age' => $patient->age,
        ];
    }

    private function normalizeGender(?string $gender): ?string
    {
        if ($gender === null || trim($gender) === '') {
            return null;
        }

        return match (strtolower(trim($gender))) {
            'm', 'male' => 'M',
            'f', 'female' => 'F',
            'o', 'other' => 'O',
            default => null,
        };
    }

    private function resolvePhotoUrl(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $trimmed = trim($path);
        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
            return $trimmed;
        }

        return url(str_starts_with($trimmed, '/') ? $trimmed : '/storage/'.ltrim($trimmed, '/'));
    }
}
