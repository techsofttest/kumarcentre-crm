<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentType;
use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AppointmentAvailabilityService;
use App\Services\AppointmentService;
use App\Services\DoctorScheduleService;
use App\Services\PatientLookupService;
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
            ->get(['id', 'specialization_id', 'name', 'profile_photo', 'public_profile_description', 'default_appointment_duration']);

        return response()->json([
            'data' => $doctors->map(fn (Doctor $doc) => [
                'id' => $doc->id,
                'name' => $doc->name,
                'specialization' => $doc->specialization?->name,
                'profile_photo' => $doc->profile_photo,
                'description' => $doc->public_profile_description,
                'slot_duration' => $doc->default_appointment_duration,
            ]),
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
     * Store a public booking request (defaults to pending_confirmation).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mobile_number' => ['required', 'string', 'max:20'],
            'alternate_contact_number' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'appointment_type' => ['required', Rule::enum(AppointmentType::class)],
            'file_number' => ['nullable', 'string', 'max:50'],
            'doctor_id' => ['required', 'exists:doctors,id'],
            'appointment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'string'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $appointmentType = AppointmentType::from($validated['appointment_type']);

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
            // New Registration: lookup by mobile or create new patient
            $patient = Patient::where('mobile_number', trim($validated['mobile_number']))->first();
            if (! $patient) {
                $patient = Patient::create([
                    'name' => trim($validated['name']),
                    'mobile_number' => trim($validated['mobile_number']),
                    'alternate_contact_number' => $validated['alternate_contact_number'] ?? null,
                    'email' => $validated['email'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                ]);
            }
        }

        $doctor = Doctor::findOrFail($validated['doctor_id']);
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
                'internal_notes' => $validated['notes'] ?? null,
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
}
