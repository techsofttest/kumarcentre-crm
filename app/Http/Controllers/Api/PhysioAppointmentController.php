<?php

namespace App\Http\Controllers\Api;

use App\Enums\PhysioAppointmentStatus;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\PhysioAppointment;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\PhysioAvailabilityService;
use App\Services\PhysioSessionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PhysioAppointmentController extends Controller
{
    public function __construct(
        private readonly PhysioAvailabilityService $availabilityService,
        private readonly PhysioSessionService $sessionService
    ) {}

    /**
     * Get available physiotherapy appointment slots for a given date.
     */
    public function slots(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'duration_minutes' => ['nullable', 'integer', 'min:10', 'max:180'],
        ]);

        $date = Carbon::parse($validated['date']);
        $duration = isset($validated['duration_minutes']) ? (int) $validated['duration_minutes'] : null;

        return response()->json([
            'date' => $date->toDateString(),
            'default_duration_minutes' => $this->availabilityService->getDefaultDurationMinutes(),
            'buffer_minutes' => $this->availabilityService->getBufferMinutes(),
            'slots' => $this->availabilityService->getAvailableSlots($date, $duration),
        ]);
    }

    /**
     * List physiotherapy appointments (filterable by date, status, referral_id, patient_id, scope=today|upcoming).
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $isPhysio = $user->isPhysiotherapist();

        $query = PhysioAppointment::with(array_values(array_filter([
            'patient:id,name,file_number,mobile_number',
            'referral:id,referral_number,status,treatment_instructions,clinical_remarks,assigned_physio_id',
            ! $isPhysio ? 'referral.billingPlan' : null,
            'physiotherapist:id,name',
            $isPhysio
                ? 'session:id,physio_appointment_id,session_number,status,started_at,completed_at'
                : 'session:id,physio_appointment_id,session_number,status,started_at,completed_at,charge_amount',
        ])));

        if ($isPhysio) {
            $query->where('physiotherapist_id', $user->id);
        }

        if ($request->filled('date')) {
            $query->whereDate('appointment_date', $request->query('date'));
        } elseif ($request->query('scope') === 'today') {
            $query->whereDate('appointment_date', Carbon::today());
        } elseif ($request->query('scope') === 'upcoming') {
            $query->whereDate('appointment_date', '>=', Carbon::today())
                ->whereIn('status', PhysioAppointmentStatus::blockingValues());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('referral_id')) {
            $query->where('referral_id', $request->query('referral_id'));
        }

        if ($request->filled('patient_id')) {
            $query->where('patient_id', $request->query('patient_id'));
        }

        $appointments = $query->orderBy('appointment_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->paginate(50);

        return response()->json([
            'data' => collect($appointments->items())->map(fn (PhysioAppointment $a) => $this->formatAppointment($a, $isPhysio)),
            'meta' => [
                'current_page' => $appointments->currentPage(),
                'last_page' => $appointments->lastPage(),
                'total' => $appointments->total(),
            ],
        ]);
    }

    /**
     * Create a new physiotherapy appointment (Receptionist / Admin).
     */
    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'referral_id' => ['required', 'integer', 'exists:physiotherapy_referrals,id'],
            'appointment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'string'],
            'duration_minutes' => ['nullable', 'integer', 'min:10', 'max:180'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $referral = PhysiotherapyReferral::with(['patient', 'billingPlan'])->findOrFail($validated['referral_id']);

        if (in_array($referral->status, [PhysioReferralStatus::Closed, PhysioReferralStatus::Cancelled], true)) {
            return response()->json([
                'message' => 'Cannot book an appointment against a closed or cancelled referral.',
            ], 422);
        }

        if ($referral->treatment_cost === null && ! $referral->billingPlan) {
            return response()->json([
                'message' => 'Please configure a treatment cost or billing arrangement for this referral before booking an appointment.',
            ], 422);
        }

        $physioId = $referral->assigned_physio_id;
        if (! $physioId) {
            $physioId = User::where('role', UserRole::Physiotherapist->value)
                ->where('is_active', true)
                ->value('id');
        }

        if (! $physioId) {
            return response()->json([
                'message' => 'No active physiotherapist is assigned or available.',
            ], 422);
        }

        $duration = isset($validated['duration_minutes'])
            ? (int) $validated['duration_minutes']
            : $this->availabilityService->getDefaultDurationMinutes();
        $buffer = $this->availabilityService->getBufferMinutes();
        $date = Carbon::parse($validated['appointment_date']);
        $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');

        $appointment = DB::transaction(function () use ($date, $startTime, $duration, $buffer, $referral, $physioId, $validated, $user) {
            $check = $this->availabilityService->validateSlot($date, $startTime, $duration, $buffer);
            if (! $check['valid']) {
                abort(422, $check['reason']);
            }

            $number = $this->generateAppointmentNumber();

            return PhysioAppointment::create([
                'appointment_number' => $number,
                'referral_id' => $referral->id,
                'patient_id' => $referral->patient_id,
                'physiotherapist_id' => $physioId,
                'appointment_date' => $date->toDateString(),
                'start_time' => $startTime,
                'end_time' => $check['end_time'],
                'buffer_minutes' => $buffer,
                'reserved_until' => $check['reserved_until'],
                'status' => PhysioAppointmentStatus::Scheduled,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]);
        });

        $appointment->load(['patient', 'referral.billingPlan', 'physiotherapist', 'session']);

        return response()->json([
            'message' => "Physiotherapy appointment {$appointment->appointment_number} scheduled.",
            'appointment' => $this->formatAppointment($appointment),
        ], 201);
    }

    /**
     * Check in patient for a physiotherapy appointment.
     */
    public function checkIn(int $id): JsonResponse
    {
        $appointment = PhysioAppointment::findOrFail($id);

        if ($appointment->status !== PhysioAppointmentStatus::Scheduled) {
            return response()->json(['message' => 'Only scheduled appointments can be checked in.'], 422);
        }

        $appointment->update([
            'status' => PhysioAppointmentStatus::CheckedIn,
            'checked_in_at' => now(),
        ]);

        return response()->json([
            'message' => 'Patient checked in for physiotherapy.',
            'status' => $appointment->fresh()->status->value,
        ]);
    }

    /**
     * Reschedule a physiotherapy appointment.
     */
    public function reschedule(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'appointment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'string'],
            'duration_minutes' => ['nullable', 'integer', 'min:10', 'max:180'],
        ]);

        $appointment = PhysioAppointment::findOrFail($id);

        if (! in_array($appointment->status, [PhysioAppointmentStatus::Scheduled, PhysioAppointmentStatus::CheckedIn], true)) {
            return response()->json(['message' => 'Only scheduled or checked-in appointments can be rescheduled.'], 422);
        }

        $duration = isset($validated['duration_minutes'])
            ? (int) $validated['duration_minutes']
            : Carbon::parse($appointment->start_time)->diffInMinutes(Carbon::parse($appointment->end_time));
        $buffer = $this->availabilityService->getBufferMinutes();
        $date = Carbon::parse($validated['appointment_date']);
        $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');

        DB::transaction(function () use ($appointment, $date, $startTime, $duration, $buffer) {
            $locked = PhysioAppointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $check = $this->availabilityService->validateSlot($date, $startTime, $duration, $buffer, $locked->id);
            if (! $check['valid']) {
                abort(422, $check['reason']);
            }

            $locked->update([
                'appointment_date' => $date->toDateString(),
                'start_time' => $startTime,
                'end_time' => $check['end_time'],
                'buffer_minutes' => $buffer,
                'reserved_until' => $check['reserved_until'],
                'status' => PhysioAppointmentStatus::Scheduled,
                'checked_in_at' => null,
            ]);
        });

        return response()->json([
            'message' => 'Physiotherapy appointment rescheduled.',
            'appointment' => $this->formatAppointment($appointment->fresh(['patient', 'referral.billingPlan', 'physiotherapist', 'session'])),
        ]);
    }

    /**
     * Cancel a physiotherapy appointment.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $appointment = PhysioAppointment::findOrFail($id);

        if (! in_array($appointment->status, [PhysioAppointmentStatus::Scheduled, PhysioAppointmentStatus::CheckedIn], true)) {
            return response()->json(['message' => 'Only scheduled or checked-in appointments can be cancelled.'], 422);
        }

        $appointment->update([
            'status' => PhysioAppointmentStatus::Cancelled,
            'cancellation_reason' => $validated['reason'],
        ]);

        return response()->json([
            'message' => 'Physiotherapy appointment cancelled.',
            'status' => PhysioAppointmentStatus::Cancelled->value,
        ]);
    }

    /**
     * Mark a physiotherapy appointment as no-show.
     */
    public function noShow(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $appointment = PhysioAppointment::findOrFail($id);

        if ($appointment->status !== PhysioAppointmentStatus::Scheduled) {
            return response()->json(['message' => 'Only scheduled appointments can be marked as no-show.'], 422);
        }

        $appointment->update([
            'status' => PhysioAppointmentStatus::NoShow,
            'no_show_reason' => $validated['reason'] ?? 'Patient did not arrive',
        ]);

        return response()->json([
            'message' => 'Physiotherapy appointment marked as no-show.',
            'status' => PhysioAppointmentStatus::NoShow->value,
        ]);
    }

    /**
     * Physiotherapist starts treatment from a checked-in physiotherapy appointment.
     */
    public function startTreatment(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $appointment = PhysioAppointment::with(
            $user->isPhysiotherapist() ? ['referral', 'session'] : ['referral.billingPlan', 'session']
        )->findOrFail($id);

        if ($user->isPhysiotherapist() && $appointment->physiotherapist_id !== null && $appointment->physiotherapist_id !== $user->id) {
            return response()->json(['message' => 'Unauthorized access to this appointment.'], 403);
        }

        if ($appointment->status !== PhysioAppointmentStatus::CheckedIn) {
            return response()->json(['message' => 'Treatment can only be started after the patient has checked in.'], 422);
        }

        if ($appointment->session) {
            return response()->json(['message' => 'A treatment session has already been created for this appointment.'], 422);
        }

        $session = DB::transaction(function () use ($appointment, $user) {
            $locked = PhysioAppointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PhysioAppointmentStatus::CheckedIn) {
                abort(422, 'Appointment is not in checked-in state.');
            }

            $session = $this->sessionService->startSession($locked->referral, $user);
            $session->update(['physio_appointment_id' => $locked->id]);

            $locked->update([
                'status' => PhysioAppointmentStatus::InProgress,
                'started_at' => now(),
                'physiotherapist_id' => $locked->physiotherapist_id ?? $user->id,
            ]);

            return $session;
        });

        return response()->json([
            'message' => "Treatment Session #{$session->session_number} started.",
            'session' => $user->isPhysiotherapist()
                ? [
                    'id' => $session->id,
                    'referral_id' => $session->referral_id,
                    'physio_appointment_id' => $session->physio_appointment_id,
                    'session_number' => $session->session_number,
                    'physiotherapist_id' => $session->physiotherapist_id,
                    'started_by' => $session->started_by,
                    'started_at' => $session->started_at,
                    'status' => $session->status?->value ?? $session->status,
                ]
                : $session,
            'appointment_status' => PhysioAppointmentStatus::InProgress->value,
        ], 201);
    }

    private function generateAppointmentNumber(): string
    {
        $year = Carbon::now()->year;
        $prefix = "PA-{$year}-";
        $latest = PhysioAppointment::where('appointment_number', 'like', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();

        $seq = 1;
        if ($latest) {
            $parts = explode('-', $latest->appointment_number);
            $seq = ((int) end($parts)) + 1;
        }

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAppointment(PhysioAppointment $a, bool $excludeFinancial = false): array
    {
        $payload = [
            'id' => $a->id,
            'appointment_number' => $a->appointment_number,
            'referral_id' => $a->referral_id,
            'referral_number' => $a->referral?->referral_number,
            'referral_status' => $a->referral?->status?->value,
            'treatment_instructions' => $a->referral?->treatment_instructions,
            'clinical_remarks' => $a->referral?->clinical_remarks,
            'patient_id' => $a->patient_id,
            'patient_name' => $a->patient?->name,
            'patient_file_number' => $a->patient?->file_number,
            'patient_mobile' => $a->patient?->mobile_number,
            'physiotherapist_id' => $a->physiotherapist_id,
            'physiotherapist_name' => $a->physiotherapist?->name,
            'appointment_date' => $a->appointment_date?->toDateString(),
            'start_time' => $a->start_time,
            'end_time' => $a->end_time,
            'buffer_minutes' => $a->buffer_minutes,
            'reserved_until' => $a->reserved_until,
            'status' => $a->status->value,
            'status_label' => $a->status->label(),
            'checked_in_at' => $a->checked_in_at?->toIso8601String(),
            'started_at' => $a->started_at?->toIso8601String(),
            'completed_at' => $a->completed_at?->toIso8601String(),
            'cancellation_reason' => $a->cancellation_reason,
            'no_show_reason' => $a->no_show_reason,
            'notes' => $a->notes,
            'session' => $a->session ? array_merge([
                'id' => $a->session->id,
                'session_number' => $a->session->session_number,
                'status' => $a->session->status->value,
            ], $excludeFinancial ? [] : [
                'charge_amount' => $a->session->charge_amount !== null ? (float) $a->session->charge_amount : null,
            ]) : null,
        ];

        if (! $excludeFinancial) {
            $payload['billing_type'] = $a->referral?->billingPlan?->billing_type?->value;
        }

        return $payload;
    }
}
