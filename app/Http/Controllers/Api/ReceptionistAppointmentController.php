<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentCollectionStage;
use App\Enums\AppointmentPaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\PaymentMethod;
use App\Enums\ReminderResponse;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AppointmentPayment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use App\Services\AppointmentAvailabilityService;
use App\Services\AppointmentCheckInService;
use App\Services\AppointmentService;
use App\Services\DoctorScheduleService;
use App\Services\PatientLookupService;
use App\Services\PatientService;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            'payments.collectedBy:id,name',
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
                ], $this->serializeAppointmentPaymentSummary($apt));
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
            'payment' => ['nullable', 'array'],
            'payment.payment_method' => ['required_with:payment', Rule::enum(PaymentMethod::class)],
            'payment.reference_number' => ['nullable', 'string', 'max:100'],
            'payment.idempotency_key' => ['nullable', 'string', 'max:100'],
            'payment.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->checkInService->checkIn(
            $id,
            $request->user(),
            (bool) ($validated['confirm_late'] ?? false),
            $validated['check_in_remarks'] ?? null,
            $validated['payment'] ?? null
        );

        if ($result['requires_confirmation']) {
            return response()->json([
                'requires_confirmation' => true,
                'check_in_type' => $result['check_in_type'],
                'warning_message' => $result['warning_message'],
                'requires_payment' => $result['requires_payment'],
                'appointment' => array_merge(
                    $result['appointment']->toArray(),
                    $this->serializeAppointmentPaymentSummary($result['appointment'])
                ),
                'status' => $result['appointment']->status->value,
                'status_label' => $result['appointment']->status->label(),
            ]);
        }

        $checkedIn = $result['appointment'];

        return response()->json([
            'requires_confirmation' => false,
            'requires_payment' => false,
            'check_in_type' => $result['check_in_type'],
            'message' => 'Patient successfully checked in and added to Doctor waiting queue.',
            'appointment' => array_merge(
                $checkedIn->toArray(),
                $this->serializeAppointmentPaymentSummary($checkedIn)
            ),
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
            'country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'mobile_number' => ['required', 'string', new ValidPhoneNumber($request->input('country_code'))],
            'alternate_country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'alternate_contact_number' => ['nullable', 'string', new ValidPhoneNumber($request->input('alternate_country_code'))],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'gender' => ['nullable', 'in:M,F,O'],
            'allow_duplicate' => ['nullable', 'boolean'],
        ]);

        $allowDuplicate = (bool) ($validated['allow_duplicate'] ?? false);
        $normalizedMobile = PhoneNumber::normalize($validated['mobile_number'], $validated['country_code'] ?? null);
        $normalizedAlternate = PhoneNumber::normalize($validated['alternate_contact_number'] ?? null, $validated['alternate_country_code'] ?? null);

        $existing = $this->patientLookupService->findByMobile(
            $normalizedMobile ?? $validated['mobile_number'],
            countryCode: $validated['country_code'] ?? null
        )->first();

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
            'mobile_number' => $normalizedMobile,
            'alternate_contact_number' => $normalizedAlternate,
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
            'collect_payment' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'payment_notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $doctor = Doctor::where('is_active', true)->findOrFail($validated['doctor_id']);
        $patient = Patient::findOrFail($validated['patient_id']);
        $type = AppointmentType::from($validated['appointment_type']);
        $collectPayment = (bool) ($validated['collect_payment'] ?? false);

        if ($collectPayment && $type !== AppointmentType::NewRegistration) {
            return response()->json([
                'message' => 'Consultation payment collection is only permitted for New Registration appointments.',
            ], 422);
        }

        if ($collectPayment && round((float) $doctor->consultation_fee, 2) > 0 && empty($validated['payment_method'])) {
            return response()->json([
                'message' => 'Payment method is required when collecting consultation fee during booking.',
                'errors' => ['payment_method' => ['The payment method field is required when collecting payment.']],
            ], 422);
        }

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
                'collect_payment' => $collectPayment,
                'payment_method' => $validated['payment_method'] ?? null,
                'payment_reference' => $validated['payment_reference'] ?? null,
                'payment_notes' => $validated['payment_notes'] ?? null,
                'idempotency_key' => $validated['idempotency_key'] ?? null,
            ], $request->user()->id);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        $appointment->load(['patient', 'doctor', 'assignedPhysiotherapist', 'payments.collectedBy:id,name']);

        return response()->json([
            'message' => 'Appointment created and confirmed successfully.',
            'appointment' => array_merge([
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
            ], $this->serializeAppointmentPaymentSummary($appointment)),
        ], 201);
    }

    /**
     * List active doctors with their specialization, consultation fee, schedules, and upcoming exceptions for reception scheduling.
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
                'consultation_fee',
                'is_active',
                'show_on_public_booking',
            ]);

        return response()->json([
            'data' => $doctors,
        ]);
    }

    /**
     * Calculate and return available time slots for any active doctor for receptionist booking.
     */
    public function doctorSlots(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'appointment_type' => ['nullable', 'string'],
        ]);

        $doctor = Doctor::where('is_active', true)->findOrFail($id);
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
     * Get consultation payment details and transaction history for an appointment.
     */
    public function payments(int $id): JsonResponse
    {
        $appointment = Appointment::with([
            'patient:id,name,file_number,mobile_number',
            'doctor:id,name',
            'payments.collectedBy:id,name',
        ])->findOrFail($id);

        return response()->json(array_merge([
            'appointment' => [
                'id' => $appointment->id,
                'reference' => $appointment->reference,
                'appointment_type' => $appointment->appointment_type->value,
                'appointment_type_label' => $appointment->appointment_type->label(),
                'status' => $appointment->status->value,
                'status_label' => $appointment->status->label(),
                'patient' => $appointment->patient,
                'doctor' => $appointment->doctor,
            ],
        ], $this->serializeAppointmentPaymentSummary($appointment)));
    }

    /**
     * Get paginated read-only consultation fee ledger for Admin and Receptionist.
     */
    public function consultationLedger(Request $request): JsonResponse
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $search = trim((string) $request->query('search', ''));
        $stage = trim((string) $request->query('collection_stage', ''));
        $method = trim((string) $request->query('payment_method', ''));

        $baseQuery = AppointmentPayment::with([
            'appointment:id,reference,appointment_type,appointment_date,status',
            'patient:id,name,file_number,mobile_number',
            'doctor:id,name',
            'collectedBy:id,name',
        ])
            ->whereHas('appointment', function ($q) {
                $q->where('appointment_type', AppointmentType::NewRegistration->value);
            });

        if ($stage !== '' && in_array($stage, [AppointmentCollectionStage::Booking->value, AppointmentCollectionStage::CheckIn->value], true)) {
            $baseQuery->where('collection_stage', $stage);
        }

        if ($method !== '') {
            $baseQuery->where('payment_method', $method);
        }

        if ($search !== '') {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('transaction_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('appointment', fn ($aq) => $aq->where('reference', 'like', "%{$search}%"))
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('file_number', 'like', "%{$search}%")
                            ->orWhere('mobile_number', 'like', "%{$search}%");
                    })
                    ->orWhereHas('doctor', fn ($dq) => $dq->where('name', 'like', "%{$search}%"));
            });
        }

        $paginated = (clone $baseQuery)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(20);

        $allPaymentsQuery = AppointmentPayment::whereHas('appointment', function ($q) {
            $q->where('appointment_type', AppointmentType::NewRegistration->value);
        });

        $totalCollected = round((float) (clone $allPaymentsQuery)->sum('amount'), 2);
        $bookingCollected = round((float) (clone $allPaymentsQuery)->where('collection_stage', AppointmentCollectionStage::Booking->value)->sum('amount'), 2);
        $checkInCollected = round((float) (clone $allPaymentsQuery)->where('collection_stage', AppointmentCollectionStage::CheckIn->value)->sum('amount'), 2);
        $transactionCount = (clone $allPaymentsQuery)->count();

        $pendingFees = round((float) Appointment::where('appointment_type', AppointmentType::NewRegistration->value)
            ->where('payment_status', AppointmentPaymentStatus::Pending->value)
            ->whereNotIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Rejected->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN consultation_fee > paid_amount THEN consultation_fee - paid_amount ELSE 0 END), 0) as pending_total')
            ->value('pending_total'), 2);

        $data = collect($paginated->items())->map(fn (AppointmentPayment $p) => [
            'id' => $p->id,
            'transaction_number' => $p->transaction_number,
            'paid_at' => $p->paid_at?->copy()->timezone($tz)->toIso8601String(),
            'paid_at_formatted' => $p->paid_at?->copy()->timezone($tz)->format('d M Y, h:i A'),
            'amount' => (float) $p->amount,
            'payment_method' => $p->payment_method?->value ?? (string) $p->payment_method,
            'payment_method_label' => $p->payment_method?->label() ?? ucfirst((string) $p->payment_method),
            'reference_number' => $p->reference_number,
            'collection_stage' => $p->collection_stage?->value ?? (string) $p->collection_stage,
            'collection_stage_label' => $p->collection_stage?->label() ?? ucfirst((string) $p->collection_stage),
            'appointment_id' => $p->appointment_id,
            'appointment_reference' => $p->appointment?->reference,
            'appointment_date' => $p->appointment?->appointment_date?->format('Y-m-d'),
            'appointment_status' => $p->appointment?->status?->value,
            'patient_name' => $p->patient?->name,
            'patient_file_number' => $p->patient?->file_number,
            'patient_mobile_number' => $p->patient?->mobile_number,
            'doctor_name' => $p->doctor?->name,
            'collected_by_name' => $p->collectedBy?->name,
            'notes' => $p->notes,
        ])->values();

        return response()->json([
            'data' => $data,
            'summary' => [
                'total_collected' => $totalCollected,
                'booking_collected' => $bookingCollected,
                'check_in_collected' => $checkInCollected,
                'pending_fees' => $pendingFees,
                'transaction_count' => $transactionCount,
            ],
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Get today's consultation payment collection summary (Asia/Kolkata, New Registration only).
     */
    public function todaysCollectionSummary(): JsonResponse
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $now = Carbon::now($tz);
        $startOfDay = $now->copy()->startOfDay();
        $endOfDay = $now->copy()->endOfDay();

        $payments = AppointmentPayment::with([
            'appointment:id,reference,appointment_type,status',
            'patient:id,name,file_number,mobile_number',
            'doctor:id,name',
            'collectedBy:id,name',
        ])
            ->whereBetween('paid_at', [$startOfDay, $endOfDay])
            ->whereHas('appointment', function ($q) {
                $q->where('appointment_type', AppointmentType::NewRegistration->value);
            })
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        $totalCollected = round((float) $payments->sum(fn (AppointmentPayment $p) => (float) $p->amount), 2);
        $bookingCollected = round((float) $payments
            ->where('collection_stage', AppointmentCollectionStage::Booking)
            ->sum(fn (AppointmentPayment $p) => (float) $p->amount), 2);
        $checkInCollected = round((float) $payments
            ->where('collection_stage', AppointmentCollectionStage::CheckIn)
            ->sum(fn (AppointmentPayment $p) => (float) $p->amount), 2);

        $byMethod = collect(PaymentMethod::cases())->map(function (PaymentMethod $method) use ($payments) {
            $matching = $payments->where('payment_method', $method);
            $sum = round((float) $matching->sum(fn (AppointmentPayment $p) => (float) $p->amount), 2);

            return [
                'payment_method' => $method->value,
                'label' => $method->label(),
                'count' => $matching->count(),
                'total' => number_format($sum, 2, '.', ''),
            ];
        })->values();

        return response()->json([
            'date' => $now->toDateString(),
            'timezone' => $tz,
            'summary' => [
                'total_collected' => number_format($totalCollected, 2, '.', ''),
                'transaction_count' => $payments->count(),
                'booking_collected' => number_format($bookingCollected, 2, '.', ''),
                'check_in_collected' => number_format($checkInCollected, 2, '.', ''),
                'by_payment_method' => $byMethod,
            ],
            'transactions' => $payments->map(fn (AppointmentPayment $p) => [
                'id' => $p->id,
                'transaction_number' => $p->transaction_number,
                'paid_at' => $p->paid_at?->copy()->timezone($tz)->toIso8601String(),
                'paid_time' => $p->paid_at?->copy()->timezone($tz)->format('h:i A'),
                'amount' => number_format((float) $p->amount, 2, '.', ''),
                'payment_method' => $p->payment_method?->value ?? (string) $p->payment_method,
                'payment_method_label' => $p->payment_method?->label() ?? ucfirst((string) $p->payment_method),
                'reference_number' => $p->reference_number,
                'collection_stage' => $p->collection_stage?->value ?? (string) $p->collection_stage,
                'collection_stage_label' => $p->collection_stage?->label() ?? ucfirst((string) $p->collection_stage),
                'appointment_id' => $p->appointment_id,
                'appointment_reference' => $p->appointment?->reference,
                'appointment_status' => $p->appointment?->status?->value,
                'patient_name' => $p->patient?->name,
                'patient_file_number' => $p->patient?->file_number,
                'doctor_name' => $p->doctor?->name,
                'collected_by_name' => $p->collectedBy?->name,
                'notes' => $p->notes,
            ])->values(),
        ]);
    }

    /**
     * Build sanitized consultation payment fields for an appointment.
     *
     * @return array{consultation_fee: string, paid_amount: string, outstanding_amount: string, payment_status: string, payment_status_label: string, payments: array<int, array<string, mixed>>}
     */
    private function serializeAppointmentPaymentSummary(Appointment $appointment): array
    {
        $isEligibleType = $appointment->appointment_type === AppointmentType::NewRegistration;
        if (! $isEligibleType) {
            return [
                'consultation_fee' => '0.00',
                'paid_amount' => '0.00',
                'outstanding_amount' => '0.00',
                'payment_status' => AppointmentPaymentStatus::NotRequired->value,
                'payment_status_label' => AppointmentPaymentStatus::NotRequired->label(),
                'payments' => [],
            ];
        }

        $tz = config('app.timezone', 'Asia/Kolkata');
        $fee = max(0.0, round((float) $appointment->consultation_fee, 2));
        $paid = max(0.0, round((float) $appointment->paid_amount, 2));
        $paymentStatus = $appointment->payment_status ?? ($fee > 0 ? AppointmentPaymentStatus::Pending : AppointmentPaymentStatus::NotRequired);
        $outstanding = $paymentStatus === AppointmentPaymentStatus::Pending ? max(0.0, round($fee - $paid, 2)) : 0.0;

        $payments = $appointment->relationLoaded('payments')
            ? $appointment->payments
            : $appointment->payments()->with('collectedBy:id,name')->get();

        return [
            'consultation_fee' => number_format($fee, 2, '.', ''),
            'paid_amount' => number_format($paid, 2, '.', ''),
            'outstanding_amount' => number_format($outstanding, 2, '.', ''),
            'payment_status' => $paymentStatus->value,
            'payment_status_label' => $paymentStatus->label(),
            'payments' => $payments->map(fn (AppointmentPayment $p) => [
                'id' => $p->id,
                'transaction_number' => $p->transaction_number,
                'amount' => number_format((float) $p->amount, 2, '.', ''),
                'payment_method' => $p->payment_method?->value ?? (string) $p->payment_method,
                'payment_method_label' => $p->payment_method?->label() ?? ucfirst((string) $p->payment_method),
                'reference_number' => $p->reference_number,
                'collection_stage' => $p->collection_stage?->value ?? (string) $p->collection_stage,
                'collection_stage_label' => $p->collection_stage?->label() ?? ucfirst((string) $p->collection_stage),
                'paid_at' => $p->paid_at?->copy()->timezone($tz)->toIso8601String(),
                'paid_at_formatted' => $p->paid_at?->copy()->timezone($tz)->format('d M Y, h:i A'),
                'collected_by' => $p->collectedBy ? [
                    'id' => $p->collectedBy->id,
                    'name' => $p->collectedBy->name,
                ] : null,
                'notes' => $p->notes,
            ])->values()->all(),
        ];
    }
}
