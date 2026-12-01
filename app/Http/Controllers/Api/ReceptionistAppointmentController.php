<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\ReminderResponse;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\AppointmentAvailabilityService;
use App\Services\AppointmentCheckInService;
use App\Services\AppointmentService;
use App\Services\DoctorScheduleService;
use App\Services\PatientLookupService;
use App\Services\PatientService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReceptionistAppointmentController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointmentService,
        private readonly PatientLookupService $patientLookupService,
        private readonly PatientService $patientService,
        private readonly DoctorScheduleService $doctorScheduleService,
        private readonly AppointmentAvailabilityService $availabilityService,
        private readonly AppointmentCheckInService $checkInService
    ) {}

    /**
     * Get categorized, paginated list of appointments with filters.
     */
    public function index(Request $request): JsonResponse
    {
        $tab = $request->query('tab', 'all'); // pending, confirmed, today, upcoming, cancelled, awaiting_reminder, declined_reminder
        $search = $request->query('search');
        $date = $request->query('date');
        $doctorId = $request->query('doctor_id');

        $tz = config('app.timezone', 'Asia/Kolkata');
        $today = Carbon::now($tz)->toDateString();

        $query = Appointment::with([
            'patient:id,name,mobile_number,alternate_contact_number,file_number',
            'doctor:id,name',
            'assignedPhysiotherapist:id,name',
            'consultation:id,appointment_id,remarks,outcome,completed_at',
            'physiotherapyReferrals:id,appointment_id',
        ])->latest('appointment_date');

        $noShowFilter = function ($q) use ($today) {
            $q->where('status', AppointmentStatus::NoShow->value)
                ->orWhere(function ($dyn) use ($today) {
                    $dyn->whereDate('appointment_date', '<', $today)
                        ->where('status', AppointmentStatus::Confirmed->value)
                        ->whereNull('checked_in_at')
                        ->whereNull('consultation_completed_at')
                        ->whereDoesntHave('consultation', fn ($cq) => $cq->whereNotNull('completed_at'));
                });
        };

        // Apply Tab Filter
        match ($tab) {
            'pending' => $query->where('status', AppointmentStatus::PendingConfirmation->value),
            'confirmed' => $query->where('status', AppointmentStatus::Confirmed->value)
                ->whereDate('appointment_date', '>=', $today),
            'awaiting_check_in' => $query->whereDate('appointment_date', $today)
                ->where('status', AppointmentStatus::Confirmed->value)
                ->whereNull('checked_in_at'),
            'no_show' => $query->where($noShowFilter),
            'today' => $query->whereDate('appointment_date', $today),
            'upcoming' => $query->whereDate('appointment_date', '>', $today)->where('status', AppointmentStatus::Confirmed->value),
            'cancelled' => $query->whereIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Rejected->value]),
            'awaiting_reminder' => $query->where('reminder_response', ReminderResponse::AwaitingResponse->value),
            'declined_reminder' => $query->where('reminder_response', ReminderResponse::No->value),
            default => null,
        };

        if ($date) {
            $query->whereDate('appointment_date', $date);
        }

        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }

        // Multi-parameter search: Patient Name, Mobile, File #, Doctor Name, Reference
        if ($search) {
            $s = trim($search);
            $query->where(function ($q) use ($s) {
                $q->where('reference', 'like', "%{$s}%")
                    ->orWhereHas('patient', function ($pq) use ($s) {
                        $pq->where('name', 'like', "%{$s}%")
                            ->orWhere('mobile_number', 'like', "%{$s}%")
                            ->orWhere('file_number', 'like', "%{$s}%");
                    })
                    ->orWhereHas('doctor', function ($dq) use ($s) {
                        $dq->where('name', 'like', "%{$s}%");
                    });
            });
        }

        $appointments = $query->paginate(50);

        $physiotherapists = User::where('role', 'physiotherapist')
            ->where('is_active', true)
            ->get(['id', 'name', 'email']);

        return response()->json([
            'data' => collect($appointments->items())->map(function (Appointment $apt) {
                $isNoShow = $this->checkInService->isDynamicNoShow($apt) || $apt->status === AppointmentStatus::NoShow;

                return array_merge($apt->toArray(), [
                    'is_no_show' => $isNoShow,
                    'display_status' => $isNoShow ? AppointmentStatus::NoShow->value : $apt->status->value,
                    'status_label' => $isNoShow ? AppointmentStatus::NoShow->label() : $apt->status->label(),
                    'doctor_remarks' => $apt->consultation?->remarks,
                    'is_referred_to_physio' => $apt->physiotherapyReferrals->isNotEmpty() || $apt->consultation?->outcome === 'referred_to_physio',
                    'check_in_eligibility' => $this->checkInService->validateEligibility($apt),
                ]);
            })->values(),
            'physiotherapists' => $physiotherapists,
            'meta' => [
                'current_page' => $appointments->currentPage(),
                'last_page' => $appointments->lastPage(),
                'per_page' => $appointments->perPage(),
                'total' => $appointments->total(),
            ],
            'counts' => [
                'pending' => Appointment::where('status', AppointmentStatus::PendingConfirmation->value)->count(),
                'confirmed' => Appointment::where('status', AppointmentStatus::Confirmed->value)
                    ->whereDate('appointment_date', '>=', $today)
                    ->count(),
                'awaiting_check_in' => Appointment::whereDate('appointment_date', $today)
                    ->where('status', AppointmentStatus::Confirmed->value)
                    ->whereNull('checked_in_at')
                    ->count(),
                'no_show' => Appointment::where($noShowFilter)->count(),
                'today' => Appointment::whereDate('appointment_date', $today)->count(),
                'upcoming' => Appointment::whereDate('appointment_date', '>', $today)->where('status', AppointmentStatus::Confirmed->value)->count(),
                'cancelled' => Appointment::whereIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Rejected->value])->count(),
                'awaiting_reminder' => Appointment::where('reminder_response', ReminderResponse::AwaitingResponse->value)->count(),
                'declined_reminder' => Appointment::where('reminder_response', ReminderResponse::No->value)->count(),
            ],
        ]);
    }

    /**
     * Confirm an appointment.
     */
    public function confirm(int $id): JsonResponse
    {
        $appointment = Appointment::findOrFail($id);

        try {
            $this->appointmentService->confirm($appointment);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Appointment confirmed successfully.',
            'status' => $appointment->fresh()->status->value,
            'status_label' => $appointment->fresh()->status->label(),
        ]);
    }

    /**
     * Validate check-in eligibility for an appointment using server timezone.
     */
    public function checkInEligibility(int $id): JsonResponse
    {
        $appointment = Appointment::findOrFail($id);

        return response()->json($this->checkInService->validateEligibility($appointment));
    }

    /**
     * Check in patient upon arrival on appointment date.
     */
    public function checkIn(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'confirm_late' => ['nullable', 'boolean'],
            'check_in_remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->checkInService->checkIn(
            $id,
            $request->user(),
            (bool) ($validated['confirm_late'] ?? false),
            $validated['check_in_remarks'] ?? null
        );

        if ($result['requires_confirmation']) {
            return response()->json([
                'requires_confirmation' => true,
                'check_in_type' => $result['check_in_type'],
                'warning_message' => $result['warning_message'],
                'appointment' => $result['appointment'],
                'status' => $result['appointment']->status->value,
                'status_label' => $result['appointment']->status->label(),
            ]);
        }

        $checkedIn = $result['appointment'];

        return response()->json([
            'requires_confirmation' => false,
            'check_in_type' => $result['check_in_type'],
            'message' => 'Patient successfully checked in and added to Doctor waiting queue.',
            'appointment' => $checkedIn,
            'status' => $checkedIn->status->value,
            'status_label' => $checkedIn->status->label(),
        ]);
    }

    /**
     * Reject an appointment with mandatory reason.
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $appointment = Appointment::findOrFail($id);
        $this->appointmentService->reject($appointment, $validated['reason']);

        return response()->json([
            'message' => 'Appointment rejected.',
            'status' => $appointment->fresh()->status->value,
        ]);
    }

    /**
     * Cancel an appointment with mandatory reason.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $appointment = Appointment::findOrFail($id);
        $this->appointmentService->cancel($appointment, $validated['reason']);

        return response()->json([
            'message' => 'Appointment cancelled.',
            'status' => $appointment->fresh()->status->value,
        ]);
    }

    /**
     * Reschedule an appointment.
     */
    public function reschedule(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'appointment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'string'],
        ]);

        $appointment = Appointment::with('doctor')->findOrFail($id);
        $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');
        $duration = $this->availabilityService->getAppointmentDuration($appointment->doctor, $appointment->appointment_type);
        $endTime = Carbon::parse($startTime)->addMinutes($duration)->format('H:i:s');

        try {
            $updated = $this->appointmentService->reschedule($appointment, [
                'appointment_date' => $validated['appointment_date'],
                'start_time' => $startTime,
                'end_time' => $endTime,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Appointment rescheduled successfully.',
            'appointment' => $updated,
        ]);
    }

    /**
     * Assign a procedure appointment to a Physiotherapist.
     */
    public function assignPhysiotherapist(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'physio_id' => ['required', 'exists:users,id'],
        ]);

        $appointment = Appointment::findOrFail($id);
        $physio = User::where('id', $validated['physio_id'])
            ->where('is_active', true)
            ->firstOrFail();

        $appointment->update([
            'assigned_physio_id' => $physio->id,
        ]);

        return response()->json([
            'message' => "Appointment assigned to {$physio->name}.",
            'assigned_physiotherapist' => [
                'id' => $physio->id,
                'name' => $physio->name,
            ],
        ]);
    }

    /**
     * Search patients by mobile number or file number.
     */
    public function searchPatients(Request $request): JsonResponse
    {
        $query = (string) $request->query('query', '');
        $type = (string) $request->query('type', 'mobile'); // 'mobile' or 'file_number'

        if (trim($query) === '') {
            return response()->json(['data' => []]);
        }

        if ($type === 'file_number') {
            $patients = $this->patientLookupService->searchByFileNumber($query);
        } else {
            $patients = $this->patientLookupService->searchByMobile($query);
        }

        return response()->json([
            'data' => $patients->map(fn (Patient $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'mobile_number' => $p->mobile_number,
                'alternate_contact_number' => $p->alternate_contact_number,
                'file_number' => $p->file_number,
                'date_of_birth' => $p->date_of_birth?->format('Y-m-d'),
                'age' => $p->age,
                'gender' => $p->gender,
                'registration_date' => $p->registration_date?->format('Y-m-d'),
            ]),
        ]);
    }

    /**
     * Quick register a new patient inline from the booking modal.
     */
    public function registerPatient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mobile_number' => ['required', 'string', 'max:20'],
            'alternate_contact_number' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'gender' => ['nullable', 'in:M,F,O'],
            'allow_duplicate' => ['nullable', 'boolean'],
        ]);

        $allowDuplicate = (bool) ($validated['allow_duplicate'] ?? false);

        // Check if an existing patient with exact same mobile number exists
        $normalizedInput = $this->patientLookupService->normalizeMobile($validated['mobile_number']);
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        $existing = Patient::query()
            ->when($isSqlite, function ($q) use ($normalizedInput) {
                $q->where('mobile_number', 'LIKE', "%{$normalizedInput}");
            }, function ($q) use ($normalizedInput) {
                $cleanMobile = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile_number, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
                $q->whereRaw("{$cleanMobile} = ?", [$normalizedInput]);
            })
            ->first();

        if ($existing && ! $allowDuplicate) {
            return response()->json([
                'message' => 'A patient with this mobile number already exists.',
                'patient' => [
                    'id' => $existing->id,
                    'name' => $existing->name,
                    'mobile_number' => $existing->mobile_number,
                    'file_number' => $existing->file_number,
                    'date_of_birth' => $existing->date_of_birth?->format('Y-m-d'),
                    'age' => $existing->age,
                    'gender' => $existing->gender,
                    'registration_date' => $existing->registration_date?->format('Y-m-d'),
                ],
                'is_existing' => true,
            ], 409);
        }

        $patient = $this->patientService->create([
            'name' => $validated['name'],
            'mobile_number' => $validated['mobile_number'],
            'alternate_contact_number' => $validated['alternate_contact_number'] ?? null,
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'registration_date' => now()->toDateString(),
            'file_number' => $this->patientService->generateNextFileNumber(),
        ]);

        return response()->json([
            'message' => 'Patient registered successfully.',
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'mobile_number' => $patient->mobile_number,
                'alternate_contact_number' => $patient->alternate_contact_number,
                'file_number' => $patient->file_number,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
                'age' => $patient->age,
                'gender' => $patient->gender,
                'registration_date' => $patient->registration_date?->format('Y-m-d'),
            ],
        ], 201);
    }

    /**
     * Create receptionist-booked appointment (Status: Confirmed immediately).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'doctor_id' => ['required', 'integer', 'exists:doctors,id'],
            'appointment_type' => ['required', Rule::enum(AppointmentType::class)],
            'appointment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'string'],
            'assigned_physio_id' => ['nullable', 'integer', 'exists:users,id'],
            'internal_notes' => ['nullable', 'string', 'max:1000'],
            'send_whatsapp' => ['nullable', 'boolean'],
        ]);

        $doctor = Doctor::where('is_active', true)->findOrFail($validated['doctor_id']);
        $patient = Patient::findOrFail($validated['patient_id']);
        $type = AppointmentType::from($validated['appointment_type']);

        // Business rule check: Review and Procedure require an existing file number
        if ($type->requiresFileNumber() && empty($patient->file_number)) {
            return response()->json([
                'message' => "Patient must have an existing file number for {$type->label()}.",
            ], 422);
        }

        // Format start and end time using configured duration
        $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');
        $duration = $this->availabilityService->getAppointmentDuration($doctor, $type);
        $endTime = Carbon::parse($startTime)->addMinutes($duration)->format('H:i:s');

        try {
            $appointment = $this->appointmentService->createReceptionistAppointment([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'appointment_type' => $type->value,
                'appointment_date' => $validated['appointment_date'],
                'start_time' => $startTime,
                'end_time' => $endTime,
                'assigned_physio_id' => $validated['assigned_physio_id'] ?? null,
                'internal_notes' => $validated['internal_notes'] ?? null,
                'send_whatsapp' => (bool) ($validated['send_whatsapp'] ?? true),
            ], $request->user()->id);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        $appointment->load(['patient', 'doctor', 'assignedPhysiotherapist']);

        return response()->json([
            'message' => 'Appointment created and confirmed successfully.',
            'appointment' => [
                'id' => $appointment->id,
                'reference' => $appointment->reference,
                'appointment_type' => $appointment->appointment_type->value,
                'appointment_date' => $appointment->appointment_date->toDateString(),
                'start_time' => Carbon::parse($appointment->start_time)->format('h:i A'),
                'end_time' => Carbon::parse($appointment->end_time)->format('h:i A'),
                'status' => $appointment->status->value,
                'status_label' => $appointment->status->label(),
                'patient' => [
                    'id' => $appointment->patient->id,
                    'name' => $appointment->patient->name,
                    'file_number' => $appointment->patient->file_number,
                    'mobile_number' => $appointment->patient->mobile_number,
                ],
                'doctor' => [
                    'id' => $appointment->doctor->id,
                    'name' => $appointment->doctor->name,
                ],
                'assigned_physiotherapist' => $appointment->assignedPhysiotherapist ? [
                    'id' => $appointment->assignedPhysiotherapist->id,
                    'name' => $appointment->assignedPhysiotherapist->name,
                ] : null,
            ],
        ], 201);
    }

    /**
     * List active doctors with their specialization, schedules, and upcoming exceptions for reception scheduling.
     */
    public function doctors(): JsonResponse
    {
        $doctors = Doctor::where('is_active', true)
            ->with([
                'specialization:id,name',
                'schedules' => function ($q) {
                    $q->orderBy('day_of_week')->with('breaks');
                },
                'exceptions' => function ($q) {
                    $q->whereDate('date', '>=', today())->orderBy('date');
                },
            ])
            ->orderBy('id')
            ->get([
                'id',
                'name',
                'specialization_id',
                'default_appointment_duration',
                'is_active',
                'show_on_public_booking',
            ]);

        return response()->json([
            'data' => $doctors,
        ]);
    }
}
