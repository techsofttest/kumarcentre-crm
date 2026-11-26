<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PhysioCostRevision;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\AppointmentService;
use App\Services\AppointmentStatusService;
use App\Services\PhysioReferralService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DoctorConsultationController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointmentService,
        private readonly AppointmentStatusService $statusService
    ) {}

    /**
     * Helper to resolve the authenticated doctor profile.
     */
    protected function getDoctorFromUser(Request $request): ?Doctor
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        return Doctor::where('user_id', $user->id)->first();
    }

    /**
     * Require a valid doctor profile for the authenticated user.
     */
    protected function requireDoctor(Request $request): Doctor
    {
        $doctor = $this->getDoctorFromUser($request);

        if (! $doctor) {
            abort(403, 'Unauthorized. No doctor profile is associated with this account.');
        }

        return $doctor;
    }

    /**
     * Get categorized appointments (Waiting, In Consultation, Completed) and summary statistics.
     */
    public function queue(Request $request): JsonResponse
    {
        $doctor = $this->requireDoctor($request);

        $date = $request->query('date', today()->toDateString());
        $search = trim((string) $request->query('search', ''));

        if (! $doctor) {
            return response()->json([
                'doctor' => null,
                'summary' => [
                    'today_total' => 0,
                    'waiting' => 0,
                    'in_consultation' => 0,
                    'completed' => 0,
                ],
                'waiting_patients' => [],
                'in_consultation' => [],
                'completed_consultations' => [],
            ]);
        }

        $baseQuery = Appointment::with([
            'patient:id,name,mobile_number,file_number,date_of_birth,gender',
            'consultation',
            'physiotherapyReferrals',
        ])
            ->where('doctor_id', $doctor->id)
            ->whereDate('appointment_date', $date);

        if ($search !== '') {
            $baseQuery->whereHas('patient', function ($pq) use ($search) {
                $pq->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%")
                    ->orWhere('file_number', 'like', "%{$search}%");
            });
        }

        // Section A: Waiting Patients (status = checked_in or in_consultation, ordered by slot with first on top)
        $waitingPatients = (clone $baseQuery)
            ->whereIn('status', [
                AppointmentStatus::CheckedIn->value,
                AppointmentStatus::InConsultation->value,
            ])
            ->orderBy('start_time', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Section B: In Consultation (status = in_consultation)
        $inConsultation = (clone $baseQuery)
            ->where('status', AppointmentStatus::InConsultation->value)
            ->orderBy('consultation_started_at', 'desc')
            ->get();

        // Section C: Completed Consultations (status = completed)
        $completedConsultations = (clone $baseQuery)
            ->where('status', AppointmentStatus::Completed->value)
            ->orderBy('consultation_completed_at', 'desc')
            ->get();

        // Summary Counts (based on today's appointments for this doctor)
        $todayQuery = Appointment::where('doctor_id', $doctor->id)
            ->whereDate('appointment_date', $date);

        $summary = [
            'today_total' => (clone $todayQuery)->count(),
            'waiting' => (clone $todayQuery)->whereIn('status', [AppointmentStatus::CheckedIn->value, AppointmentStatus::InConsultation->value])->count(),
            'in_consultation' => (clone $todayQuery)->where('status', AppointmentStatus::InConsultation->value)->count(),
            'completed' => (clone $todayQuery)->where('status', AppointmentStatus::Completed->value)->count(),
        ];

        return response()->json([
            'date' => $date,
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialization' => $doctor->specialization?->name ?? 'Specialist',
            ],
            'summary' => $summary,
            'waiting_patients' => $waitingPatients,
            'in_consultation' => $inConsultation,
            'completed_consultations' => $completedConsultations,
        ]);
    }

    /**
     * Start a consultation for a checked-in appointment.
     */
    public function startConsultation(Request $request, int $id): JsonResponse
    {
        $doctor = $this->requireDoctor($request);
        $appointment = Appointment::with('patient')->findOrFail($id);

        if ($appointment->doctor_id !== $doctor->id) {
            return response()->json(['message' => 'Unauthorized. This appointment belongs to another doctor.'], 403);
        }

        if ($appointment->status !== AppointmentStatus::CheckedIn && $appointment->status !== AppointmentStatus::InConsultation) {
            return response()->json([
                'message' => 'Consultations can only be started for patients who have been checked in by reception.',
            ], 422);
        }

        // Start consultation if not already started
        if ($appointment->status === AppointmentStatus::CheckedIn) {
            $this->statusService->transition(
                $appointment,
                AppointmentStatus::InConsultation,
                $request->user()?->id
            );
            $appointment->update([
                'consultation_started_at' => now(),
            ]);
        }

        // Find or create single consultation record
        $consultation = Consultation::firstOrCreate(
            ['appointment_id' => $appointment->id],
            [
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'outcome' => 'in_progress',
                'started_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'Consultation started.',
            'appointment' => $appointment->fresh(['patient', 'consultation']),
            'consultation' => $consultation,
        ]);
    }

    /**
     * Get patient consultation details, current consultation draft, and past consultation history.
     */
    public function getConsultationDetails(Request $request, int $id): JsonResponse
    {
        $doctor = $this->requireDoctor($request);
        $appointment = Appointment::with([
            'patient',
            'consultation',
            'physiotherapyReferrals',
        ])->findOrFail($id);

        if ($appointment->doctor_id !== $doctor->id) {
            return response()->json(['message' => 'Unauthorized. This appointment belongs to another doctor.'], 403);
        }

        // Retrieve past consultations for this patient (chronological order, newest first)
        $previousConsultations = Consultation::with(['doctor:id,name', 'physiotherapyReferral'])
            ->where('patient_id', $appointment->patient_id)
            ->where('id', '!=', $appointment->consultation?->id ?? 0)
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->get()
            ->map(fn (Consultation $c) => [
                'id' => $c->id,
                'consultation_date' => $c->completed_at?->format('Y-m-d') ?? $c->created_at->format('Y-m-d'),
                'doctor_name' => $c->doctor?->name ?? 'Doctor',
                'remarks' => $c->remarks,
                'outcome' => $c->outcome,
                'referred_to_physio' => $c->outcome === 'referred_to_physio' || $c->physiotherapyReferral !== null,
                'physiotherapy_instructions' => $c->physiotherapyReferral?->treatment_instructions,
            ]);

        return response()->json([
            'appointment' => $appointment,
            'consultation' => $appointment->consultation,
            'patient_history' => $previousConsultations,
        ]);
    }

    /**
     * Save draft remarks during an active consultation.
     */
    public function saveDraft(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);

        $doctor = $this->requireDoctor($request);
        $appointment = Appointment::findOrFail($id);

        if ($appointment->doctor_id !== $doctor->id) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if (! in_array($appointment->status, [AppointmentStatus::CheckedIn, AppointmentStatus::InConsultation], true)) {
            return response()->json([
                'message' => 'Draft remarks can only be saved for checked-in or in-consultation appointments.',
            ], 422);
        }

        $consultation = Consultation::firstOrCreate(
            ['appointment_id' => $appointment->id],
            [
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'outcome' => 'in_progress',
                'started_at' => now(),
            ]
        );

        $consultation->update([
            'remarks' => $validated['remarks'] ?? '',
        ]);

        return response()->json([
            'message' => 'Draft remarks saved.',
            'consultation' => $consultation->fresh(),
        ]);
    }

    /**
     * Complete consultation with either standard completion or physiotherapy referral.
     */
    public function completeConsultation(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:5000'],
            'outcome' => ['required', 'in:completed,referred_to_physio'],
            'treatment_instructions' => ['nullable', 'required_if:outcome,referred_to_physio', 'string', 'max:2000'],
            'assigned_physio_id' => ['nullable', 'required_if:outcome,referred_to_physio', 'integer', 'exists:users,id'],
            'treatment_cost' => ['nullable', 'required_if:outcome,referred_to_physio', 'numeric', 'min:0'],
        ]);

        if ($validated['outcome'] === 'referred_to_physio') {
            $physio = User::where('id', $validated['assigned_physio_id'])
                ->where('role', UserRole::Physiotherapist->value)
                ->where('is_active', true)
                ->first();

            if (! $physio) {
                return response()->json([
                    'message' => 'The selected user is not an active physiotherapist.',
                ], 422);
            }
        }

        $doctor = $this->requireDoctor($request);
        $appointment = Appointment::with(['patient', 'consultation'])->findOrFail($id);

        if ($appointment->doctor_id !== $doctor->id) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if ($appointment->status === AppointmentStatus::Completed) {
            return response()->json([
                'message' => 'This consultation has already been completed.',
            ], 422);
        }

        if (! in_array($appointment->status, [AppointmentStatus::CheckedIn, AppointmentStatus::InConsultation], true)) {
            return response()->json([
                'message' => 'Consultations can only be completed for checked-in or in-consultation appointments.',
            ], 422);
        }

        $consultation = DB::transaction(function () use ($request, $appointment, $validated) {
            $lockedAppointment = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAppointment->status === AppointmentStatus::Completed) {
                abort(422, 'This consultation has already been completed.');
            }

            $consultation = Consultation::firstOrCreate(
                ['appointment_id' => $lockedAppointment->id],
                [
                    'patient_id' => $lockedAppointment->patient_id,
                    'doctor_id' => $lockedAppointment->doctor_id,
                    'started_at' => now(),
                ]
            );

            $consultation->update([
                'remarks' => $validated['remarks'],
                'outcome' => $validated['outcome'],
                'completed_by' => $request->user()?->id,
                'completed_at' => now(),
            ]);

            // If outcome is referred_to_physio, create physiotherapy referral record (awaiting billing configuration)
            if ($validated['outcome'] === 'referred_to_physio') {
                $treatmentCost = isset($validated['treatment_cost']) ? round((float) $validated['treatment_cost'], 2) : null;

                $referral = PhysiotherapyReferral::firstOrCreate(
                    ['appointment_id' => $lockedAppointment->id],
                    [
                        'referral_number' => app(PhysioReferralService::class)->generateReferralNumber(),
                        'patient_id' => $lockedAppointment->patient_id,
                        'consultation_id' => $consultation->id,
                        'referring_doctor_id' => $lockedAppointment->doctor_id,
                        'assigned_physio_id' => $validated['assigned_physio_id'],
                        'referral_date' => now()->toDateString(),
                        'clinical_remarks' => $validated['remarks'],
                        'treatment_instructions' => $validated['treatment_instructions'],
                        'treatment_cost' => $treatmentCost,
                        'status' => PhysioReferralStatus::AwaitingBilling->value,
                        'created_by' => $request->user()?->id,
                    ]
                );

                if ($treatmentCost !== null && $referral->wasRecentlyCreated) {
                    PhysioCostRevision::create([
                        'referral_id' => $referral->id,
                        'previous_cost' => null,
                        'new_cost' => $treatmentCost,
                        'reason' => 'Initial agreed treatment cost',
                        'changed_by' => $request->user()?->id,
                    ]);
                }
            }

            $this->statusService->transition(
                $lockedAppointment,
                AppointmentStatus::Completed,
                $request->user()?->id
            );
            $lockedAppointment->update([
                'consultation_completed_at' => now(),
            ]);

            return $consultation;
        });

        return response()->json([
            'message' => $validated['outcome'] === 'referred_to_physio'
                ? 'Consultation completed and patient successfully referred to Physiotherapy.'
                : 'Consultation marked as completed.',
            'appointment' => $appointment->fresh(['consultation', 'physiotherapyReferrals']),
            'consultation' => $consultation->fresh(),
        ]);
    }

    /**
     * Get doctor's appointments with day, week, month range and status/type filters.
     */
    public function appointments(Request $request): JsonResponse
    {
        $doctor = $this->getDoctorFromUser($request);
        if (! $doctor) {
            return response()->json([
                'message' => 'No linked doctor profile found for this user.',
            ], 403);
        }

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $date = $request->query('date', today()->toDateString());
        $status = $request->query('status');
        $type = $request->query('type');
        $search = trim((string) $request->query('search', ''));

        $query = Appointment::with([
            'patient:id,name,mobile_number,file_number,date_of_birth,gender',
            'consultation',
            'physiotherapyReferrals',
        ])->where('doctor_id', $doctor->id);

        if ($startDate && $endDate) {
            $query->whereBetween('appointment_date', [$startDate, $endDate]);
        } elseif ($date) {
            $query->whereDate('appointment_date', $date);
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($type && $type !== 'all') {
            $query->where('appointment_type', $type);
        }

        if ($search !== '') {
            $query->whereHas('patient', function ($pq) use ($search) {
                $pq->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%")
                    ->orWhere('file_number', 'like', "%{$search}%");
            });
        }

        $appointments = $query->orderBy('appointment_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->get();

        // Summary counts for current filtered date / range
        $summaryQuery = Appointment::where('doctor_id', $doctor->id);
        if ($startDate && $endDate) {
            $summaryQuery->whereBetween('appointment_date', [$startDate, $endDate]);
        } elseif ($date) {
            $summaryQuery->whereDate('appointment_date', $date);
        }

        $summary = [
            'total' => (clone $summaryQuery)->count(),
            'confirmed' => (clone $summaryQuery)->where('status', AppointmentStatus::Confirmed->value)->count(),
            'checked_in' => (clone $summaryQuery)->where('status', AppointmentStatus::CheckedIn->value)->count(),
            'in_consultation' => (clone $summaryQuery)->where('status', AppointmentStatus::InConsultation->value)->count(),
            'completed' => (clone $summaryQuery)->where('status', AppointmentStatus::Completed->value)->count(),
            'cancelled' => (clone $summaryQuery)->whereIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Rejected->value])->count(),
        ];

        return response()->json([
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialization' => $doctor->specialization?->name ?? 'Specialist',
            ],
            'appointments' => $appointments,
            'summary' => $summary,
        ]);
    }

    /**
     * Get doctor's patient list with last consultation date and upcoming appointment.
     */
    public function patients(Request $request): JsonResponse
    {
        $doctor = $this->getDoctorFromUser($request);
        if (! $doctor) {
            $doctorIdParam = $request->query('doctor_id');
            $doctor = $doctorIdParam ? Doctor::find($doctorIdParam) : Doctor::where('is_active', true)->first();
        }

        if (! $doctor) {
            return response()->json([
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 0],
            ]);
        }

        $search = trim((string) $request->query('search', ''));
        $perPage = (int) $request->query('per_page', 20);

        // Only include patients the logged-in doctor has consulted before
        $query = Patient::where(function ($sub) use ($doctor) {
            $sub->whereHas('consultations', function ($cq) use ($doctor) {
                $cq->where('doctor_id', $doctor->id)
                    ->whereNotNull('completed_at');
            })->orWhereHas('appointments', function ($aq) use ($doctor) {
                $aq->where('doctor_id', $doctor->id)
                    ->where(function ($st) {
                        $st->where('status', AppointmentStatus::Completed->value)
                            ->orWhereNotNull('consultation_completed_at');
                    });
            });
        });

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%")
                    ->orWhere('file_number', 'like', "%{$search}%");
            });
        }

        $patients = $query->latest('id')->paginate($perPage);

        $items = collect($patients->items())->map(function (Patient $patient) use ($doctor) {
            $lastConsultation = Consultation::where('patient_id', $patient->id)
                ->where('doctor_id', $doctor->id)
                ->whereNotNull('completed_at')
                ->latest('completed_at')
                ->first();

            $upcomingAppointment = Appointment::where('patient_id', $patient->id)
                ->where('doctor_id', $doctor->id)
                ->whereDate('appointment_date', '>=', today())
                ->whereIn('status', [
                    AppointmentStatus::Confirmed->value,
                    AppointmentStatus::CheckedIn->value,
                    AppointmentStatus::InConsultation->value,
                ])
                ->orderBy('appointment_date', 'asc')
                ->orderBy('start_time', 'asc')
                ->first();

            return [
                'id' => $patient->id,
                'name' => $patient->name,
                'file_number' => $patient->file_number,
                'mobile_number' => $patient->mobile_number,
                'age' => $patient->age,
                'gender' => $patient->gender,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
                'registration_date' => $patient->registration_date?->format('Y-m-d'),
                'last_consultation_date' => $lastConsultation?->completed_at?->format('Y-m-d'),
                'upcoming_appointment' => $upcomingAppointment ? [
                    'id' => $upcomingAppointment->id,
                    'reference' => $upcomingAppointment->reference,
                    'appointment_date' => $upcomingAppointment->appointment_date?->format('Y-m-d') ?? (string) $upcomingAppointment->appointment_date,
                    'start_time' => $upcomingAppointment->start_time,
                    'status' => $upcomingAppointment->status->value,
                ] : null,
            ];
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $patients->currentPage(),
                'last_page' => $patients->lastPage(),
                'per_page' => $patients->perPage(),
                'total' => $patients->total(),
            ],
        ]);
    }

    /**
     * Get consolidated patient profile for a doctor: basic info, appointments, consultations, and physio referrals.
     */
    public function patientProfile(Request $request, int $id): JsonResponse
    {
        $doctor = $this->getDoctorFromUser($request);
        if (! $doctor) {
            $doctorIdParam = $request->query('doctor_id');
            $doctor = $doctorIdParam ? Doctor::find($doctorIdParam) : Doctor::where('is_active', true)->first();
        }

        $patient = Patient::findOrFail($id);

        $appointments = Appointment::where('patient_id', $patient->id)
            ->with(['doctor:id,name', 'assignedPhysiotherapist:id,name', 'consultation'])
            ->orderBy('appointment_date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        $consultations = Consultation::where('patient_id', $patient->id)
            ->with(['doctor:id,name', 'physiotherapyReferral', 'appointment'])
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->get()
            ->map(fn (Consultation $c) => [
                'id' => $c->id,
                'appointment_id' => $c->appointment_id,
                'appointment_reference' => $c->appointment?->reference,
                'appointment_notes' => $c->appointment?->internal_notes,
                'consultation_date' => $c->completed_at?->format('Y-m-d') ?? $c->created_at->format('Y-m-d'),
                'doctor_name' => $c->doctor?->name ?? 'Doctor',
                'remarks' => $c->remarks,
                'doctor_remarks' => $c->remarks,
                'outcome' => $c->outcome,
                'referred_to_physio' => $c->outcome === 'referred_to_physio' || $c->physiotherapyReferral !== null,
                'physiotherapy_instructions' => $c->physiotherapyReferral?->treatment_instructions,
                'physiotherapy_status' => $c->physiotherapyReferral?->status,
                'physiotherapy_completion_notes' => $c->physiotherapyReferral?->completion_notes,
                'completed_at' => $c->completed_at?->toIso8601String(),
            ]);

        $physioReferrals = PhysiotherapyReferral::where('patient_id', $patient->id)
            ->with(['referringDoctor:id,name', 'assignedPhysiotherapist:id,name', 'appointment'])
            ->latest('id')
            ->get()
            ->map(fn (PhysiotherapyReferral $r) => [
                'id' => $r->id,
                'referral_date' => $r->created_at->format('Y-m-d'),
                'referring_doctor' => $r->referringDoctor?->name ?? 'Doctor',
                'assigned_physiotherapist' => $r->assignedPhysiotherapist?->name,
                'treatment_instructions' => $r->treatment_instructions,
                'status' => $r->status,
                'completion_notes' => $r->completion_notes,
                'completed_at' => $r->completed_at?->format('Y-m-d H:i'),
            ]);

        return response()->json([
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'file_number' => $patient->file_number,
                'mobile_number' => $patient->mobile_number,
                'alternate_contact_number' => $patient->alternate_contact_number,
                'email' => $patient->email,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
                'age' => $patient->age,
                'gender' => $patient->gender,
                'registration_date' => $patient->registration_date?->format('Y-m-d'),
                'notes' => $patient->notes,
            ],
            'appointments' => $appointments,
            'consultations' => $consultations,
            'physiotherapy_referrals' => $physioReferrals,
        ]);
    }

    /**
     * Get completed consultation history with search & filters.
     */
    public function consultationHistory(Request $request): JsonResponse
    {
        $doctor = $this->getDoctorFromUser($request);
        if (! $doctor) {
            $doctorIdParam = $request->query('doctor_id');
            $doctor = $doctorIdParam ? Doctor::find($doctorIdParam) : Doctor::where('is_active', true)->first();
        }

        if (! $doctor) {
            return response()->json([
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 0],
            ]);
        }

        $search = trim((string) $request->query('search', ''));
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $outcome = $request->query('outcome');
        $referredToPhysio = $request->query('referred_to_physio');
        $perPage = (int) $request->query('per_page', 20);

        $query = Consultation::with([
            'patient:id,name,mobile_number,file_number,date_of_birth,gender',
            'appointment:id,reference,appointment_type,appointment_date,start_time,end_time,status',
            'physiotherapyReferral',
        ])
            ->where('doctor_id', $doctor->id)
            ->whereNotNull('completed_at');

        if ($search !== '') {
            $query->whereHas('patient', function ($pq) use ($search) {
                $pq->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%")
                    ->orWhere('file_number', 'like', "%{$search}%");
            });
        }

        if ($startDate && $endDate) {
            $query->whereBetween('completed_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ]);
        }

        if ($outcome && $outcome !== 'all') {
            $query->where('outcome', $outcome);
        }

        if ($referredToPhysio !== null && $referredToPhysio !== '' && $referredToPhysio !== 'all') {
            if ($referredToPhysio === '1' || $referredToPhysio === 'true') {
                $query->where(function ($q) {
                    $q->where('outcome', 'referred_to_physio')
                        ->orWhereHas('physiotherapyReferral');
                });
            } elseif ($referredToPhysio === '0' || $referredToPhysio === 'false') {
                $query->where('outcome', 'completed')
                    ->whereDoesntHave('physiotherapyReferral');
            }
        }

        $consultations = $query->latest('completed_at')->paginate($perPage);

        return response()->json([
            'data' => $consultations->items(),
            'meta' => [
                'current_page' => $consultations->currentPage(),
                'last_page' => $consultations->lastPage(),
                'per_page' => $consultations->perPage(),
                'total' => $consultations->total(),
            ],
        ]);
    }

    /**
     * Get single consultation detail.
     */
    public function consultationDetail(Request $request, int $id): JsonResponse
    {
        $doctor = $this->requireDoctor($request);
        $consultation = Consultation::with([
            'patient',
            'appointment',
            'physiotherapyReferral.assignedPhysiotherapist',
            'doctor.specialization',
        ])->findOrFail($id);

        if ($consultation->doctor_id !== $doctor->id) {
            return response()->json(['message' => 'Unauthorized access to consultation.'], 403);
        }

        return response()->json([
            'consultation' => $consultation,
        ]);
    }

    /**
     * Get doctor profile details.
     */
    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        $doctor = $this->getDoctorFromUser($request);

        if (! $doctor) {
            $doctor = Doctor::with('specialization')->where('is_active', true)->first();
        } else {
            $doctor->load('specialization');
        }

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'mobile_number' => $user->mobile_number,
                'role' => $user->role->value,
                'role_label' => $user->role->label(),
            ],
            'doctor' => $doctor ? [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'email' => $doctor->email,
                'mobile_number' => $doctor->mobile_number,
                'specialization' => $doctor->specialization?->name ?? 'Specialist',
                'specialization_id' => $doctor->specialization_id,
                'profile_photo' => $doctor->profile_photo,
                'public_profile_description' => $doctor->public_profile_description,
                'default_appointment_duration' => $doctor->default_appointment_duration,
            ] : null,
        ]);
    }

    /**
     * Update doctor profile details.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $doctor = $this->getDoctorFromUser($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'mobile_number' => ['required', 'string', 'max:20'],
            'public_profile_description' => ['nullable', 'string', 'max:1000'],
            'profile_photo' => ['nullable', 'string', 'max:500'],
        ]);

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'mobile_number' => $validated['mobile_number'],
        ]);

        if ($doctor) {
            $doctor->update([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'mobile_number' => $validated['mobile_number'],
                'public_profile_description' => $validated['public_profile_description'] ?? $doctor->public_profile_description,
                'profile_photo' => $validated['profile_photo'] ?? $doctor->profile_photo,
            ]);
        }

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => $user->fresh(),
            'doctor' => $doctor?->fresh(['specialization']),
        ]);
    }

    /**
     * Change password securely.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'message' => 'The provided current password does not match our records.',
                'errors' => [
                    'current_password' => ['The current password is incorrect.'],
                ],
            ], 422);
        }

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        return response()->json([
            'message' => 'Password changed successfully.',
        ]);
    }
}
