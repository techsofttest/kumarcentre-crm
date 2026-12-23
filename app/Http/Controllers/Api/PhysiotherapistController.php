<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Enums\PhysioSessionStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PhysioLedgerEntry;
use App\Models\PhysioSession;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\AppointmentService;
use App\Services\PhysioLedgerExportService;
use App\Services\PhysioLedgerService;
use App\Services\PhysioReferralService;
use App\Services\PhysioSessionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PhysiotherapistController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointmentService,
        private readonly PhysioReferralService $referralService,
        private readonly PhysioSessionService $sessionService,
        private readonly PhysioLedgerService $ledgerService
    ) {}

    /**
     * Check if user is authorized to access a given referral.
     */
    protected function authorizeReferralAccess(User $user, PhysiotherapyReferral $referral): void
    {
        if ($user->isAdmin() || $user->isReceptionist()) {
            return;
        }

        if ($user->isPhysiotherapist()) {
            if ($referral->assigned_physio_id !== $user->id) {
                abort(403, 'Unauthorized access to this physiotherapy referral.');
            }

            return;
        }

        abort(403, 'Unauthorized access.');
    }

    /**
     * Physiotherapist Dashboard: summary cards, today's sessions, and assigned patients/referrals.
     */
    public function dashboard(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $isPhysio = $user->isPhysiotherapist();

        $referralQuery = PhysiotherapyReferral::query();
        if ($isPhysio) {
            $referralQuery->where('assigned_physio_id', $user->id);
        }

        // Summary Counts
        $totalAssignedPatients = (clone $referralQuery)->distinct('patient_id')->count('patient_id');
        $newReferralsCount = (clone $referralQuery)->whereIn('status', [
            PhysioReferralStatus::New->value,
            PhysioReferralStatus::Pending->value,
            PhysioReferralStatus::AwaitingBilling->value,
        ])->count();
        $undergoingTreatmentCount = (clone $referralQuery)->where('status', PhysioReferralStatus::InProgress->value)->count();
        $completedSessionsCount = PhysioSession::where('status', PhysioSessionStatus::Completed->value)
            ->when($isPhysio, fn ($q) => $q->where('physiotherapist_id', $user->id))
            ->count();
        $awaitingClosureCount = (clone $referralQuery)->where('status', PhysioReferralStatus::TreatmentCompleted->value)->count();

        // Today's Scheduled / Active Treatment Sessions
        $todaySessionsQuery = PhysioSession::with(array_values(array_filter([
            'referral.patient:id,name,file_number,mobile_number',
            ! $isPhysio ? 'referral.billingPlan' : null,
            'physiotherapist:id,name',
        ])))
            ->whereDate('started_at', Carbon::today())
            ->when($isPhysio, fn ($q) => $q->where('physiotherapist_id', $user->id))
            ->orderBy('started_at', 'desc');

        $todaySessions = $todaySessionsQuery->get()->map(fn (PhysioSession $s) => [
            'id' => $s->id,
            'session_number' => $s->session_number,
            'status' => $s->status->value,
            'status_label' => $s->status->label(),
            'started_at' => $s->started_at?->format('H:i'),
            'completed_at' => $s->completed_at?->format('H:i'),
            'treatment_performed' => $s->treatment_performed,
            'physiotherapist_name' => $s->physiotherapist?->name ?? 'Physiotherapist',
            'referral_id' => $s->referral_id,
            'referral_number' => $s->referral?->referral_number,
            'patient_name' => $s->referral?->patient?->name,
            'patient_file_number' => $s->referral?->patient?->file_number,
            'patient_mobile_number' => $s->referral?->patient?->mobile_number,
        ]);

        // Today's Sessions Count
        $todaySessionsCount = $todaySessions->count();

        // My Patients / Referrals table with search and filters
        $search = trim((string) $request->query('search', ''));
        $filterStatus = $request->query('filter', '');

        $withRelations = [
            'patient',
            'referringDoctor:id,name',
            'assignedPhysiotherapist:id,name',
            'activeVisit',
            'activeSession',
            'sessions' => fn ($q) => $q->orderBy('session_number', 'desc'),
        ];

        if (! $isPhysio) {
            $withRelations[] = 'billingPlan';
            $withRelations[] = 'ledgerEntries';
        }

        $patientsQuery = (clone $referralQuery)->with($withRelations);

        if ($search !== '') {
            $patientsQuery->where(function ($q) use ($search) {
                $q->where('referral_number', 'like', "%{$search}%")
                    ->orWhere('treatment_instructions', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('mobile_number', 'like', "%{$search}%")
                            ->orWhere('file_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($filterStatus === 'new') {
            $patientsQuery->whereIn('status', [
                PhysioReferralStatus::New->value,
                PhysioReferralStatus::Pending->value,
                PhysioReferralStatus::AwaitingBilling->value,
            ]);
        } elseif ($filterStatus === 'in_progress') {
            $patientsQuery->where('status', PhysioReferralStatus::InProgress->value);
        } elseif ($filterStatus === 'treatment_completed') {
            $patientsQuery->where('status', PhysioReferralStatus::TreatmentCompleted->value);
        } elseif ($filterStatus === 'closed') {
            $patientsQuery->where('status', PhysioReferralStatus::Closed->value);
        } elseif ($filterStatus === 'cancelled') {
            $patientsQuery->where('status', PhysioReferralStatus::Cancelled->value);
        }

        $paginated = $patientsQuery->latest('id')->paginate(20);

        // Map referrals data
        $referralsData = collect($paginated->items())->map(function (PhysiotherapyReferral $r) use ($isPhysio) {
            $lastSession = $r->sessions->first();

            $item = [
                'id' => $r->id,
                'referral_number' => $r->referral_number ?? "PR-{$r->id}",
                'patient' => [
                    'id' => $r->patient?->id,
                    'name' => $r->patient?->name,
                    'file_number' => $r->patient?->file_number,
                    'mobile_number' => $r->patient?->mobile_number,
                    'age' => $r->patient?->age,
                    'gender' => $r->patient?->gender,
                ],
                'referral_date' => $r->referral_date?->format('Y-m-d') ?? $r->created_at?->format('Y-m-d'),
                'referring_doctor' => $r->referringDoctor?->name ?? $r->referred_by ?? 'Dr. Sasikumar',
                'assigned_physiotherapist' => $r->assignedPhysiotherapist?->name ?? 'Unassigned',
                'status' => $r->status?->value ?? 'new',
                'status_label' => $r->status?->label() ?? 'New Referral',
                'visit_status' => $r->activeVisit?->status ?? ($r->sessions_completed_count > 0 ? 'completed' : 'not_checked_in'),
                'active_visit_id' => $r->activeVisit?->id,
                'checked_in_at' => $r->activeVisit?->checked_in_at?->toIso8601String(),
                'active_session_id' => $r->activeSession?->id,
                'active_session_number' => $r->activeSession?->session_number,
                'treatment_instructions' => $r->treatment_instructions,
                'sessions_completed' => $r->sessions_completed_count,
                'sessions_remaining' => $r->sessions_remaining_count,
                'last_session_date' => $lastSession?->started_at?->format('Y-m-d'),
            ];

            if (! $isPhysio) {
                $billingPlan = $r->billingPlan;
                $item['billing_configured'] = $billingPlan !== null;
                $item['billing_model'] = $billingPlan?->billing_type?->label() ?? 'Not Configured';
                $item['billing_type'] = $billingPlan?->billing_type?->value;
                $item['session_charge'] = $billingPlan?->session_charge !== null ? (float) $billingPlan->session_charge : null;
                $item['package_name'] = $billingPlan?->package_name;
                $item['package_price'] = $billingPlan?->package_price !== null ? (float) $billingPlan->package_price : null;
                $item['included_sessions'] = $billingPlan?->included_sessions;
                $item['total_charges'] = $r->total_charges;
                $item['total_payments'] = $r->total_payments;
                $item['outstanding_balance'] = $r->outstanding_balance;
                $item['available_advance_credit'] = $r->available_advance_credit;
                $item['payment_status'] = ($billingPlan === null && $r->treatment_cost === null) ? 'Awaiting Billing' : $r->payment_status;
            }

            return $item;
        });

        // Optional filter for outstanding payments after calculating balance (Admin & Receptionist only)
        if (! $isPhysio && $filterStatus === 'outstanding') {
            $referralsData = $referralsData->filter(fn ($item) => $item['outstanding_balance'] > 0)->values();
        }

        return response()->json([
            'summary' => [
                'total_assigned_patients' => $totalAssignedPatients,
                'new_referrals' => $newReferralsCount,
                'undergoing_treatment' => $undergoingTreatmentCount,
                'today_sessions' => $todaySessionsCount,
                'completed_sessions' => $completedSessionsCount,
                'awaiting_closure' => $awaitingClosureCount,
            ],
            'today_sessions' => $todaySessions,
            'referrals' => [
                'data' => $referralsData,
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'total' => $paginated->total(),
                    'per_page' => $paginated->perPage(),
                ],
            ],
        ]);
    }

    /**
     * Get detailed patient/referral information for the 4 tabs.
     */
    public function showReferral(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $isPhysio = $user->isPhysiotherapist();

        $relations = [
            'patient',
            'referringDoctor:id,name',
            'assignedPhysiotherapist:id,name',
            'createdBy:id,name',
            'closedBy:id,name',
            'sessions.physiotherapist:id,name',
        ];

        if (! $isPhysio) {
            $relations = array_merge($relations, [
                'billingPlan',
                'ledgerEntries.createdBy:id,name',
                'ledgerEntries.receivedBy:id,name',
                'ledgerEntries.allocationsAsCharge',
                'ledgerEntries.allocationsAsPayment',
                'costRevisions.changedBy:id,name',
            ]);
        }

        /** @var PhysiotherapyReferral $referral */
        $referral = PhysiotherapyReferral::with($relations)->findOrFail($id);

        $this->authorizeReferralAccess($user, $referral);

        // Active Session
        $activeSession = $referral->sessions->firstWhere('status', PhysioSessionStatus::InProgress);

        // Formatted Sessions
        $sessionsList = $referral->sessions->map(function (PhysioSession $s) use ($isPhysio) {
            $sessionData = [
                'id' => $s->id,
                'session_number' => $s->session_number,
                'date' => $s->started_at?->format('Y-m-d'),
                'start_time' => $s->started_at?->format('H:i'),
                'end_time' => $s->completed_at?->format('H:i'),
                'physiotherapist_name' => $s->physiotherapist?->name ?? 'Physiotherapist',
                'treatment_performed' => $s->treatment_performed,
                'patient_response' => $s->patient_response,
                'progress_remarks' => $s->progress_remarks,
                'additional_notes' => $s->additional_notes,
                'status' => $s->status->value,
                'status_label' => $s->status->label(),
            ];

            if (! $isPhysio) {
                $sessionData['charge_amount'] = $s->charge_amount;
            }

            return $sessionData;
        });

        $responsePayload = [
            'referral' => [
                'id' => $referral->id,
                'referral_number' => $referral->referral_number ?? "PR-{$referral->id}",
                'referral_date' => $referral->referral_date?->format('Y-m-d') ?? $referral->created_at?->format('Y-m-d'),
                'referring_doctor' => $referral->referringDoctor?->name ?? $referral->referred_by ?? 'Dr. Sasikumar',
                'assigned_physiotherapist' => $referral->assignedPhysiotherapist?->name ?? 'Unassigned',
                'assigned_physio_id' => $referral->assigned_physio_id,
                'clinical_remarks' => $referral->clinical_remarks,
                'treatment_instructions' => $referral->treatment_instructions,
                'status' => $referral->status?->value ?? 'new',
                'status_label' => $referral->status?->label() ?? 'New Referral',
                'completion_notes' => $referral->completion_notes,
                'treatment_completed_at' => $referral->treatment_completed_at?->format('Y-m-d H:i'),
                'closed_at' => $referral->closed_at?->format('Y-m-d H:i'),
            ],
            'patient' => [
                'id' => $referral->patient?->id,
                'name' => $referral->patient?->name,
                'file_number' => $referral->patient?->file_number,
                'mobile_number' => $referral->patient?->mobile_number,
                'alternate_contact_number' => $referral->patient?->alternate_contact_number,
                'email' => $referral->patient?->email,
                'date_of_birth' => $referral->patient?->date_of_birth?->format('Y-m-d'),
                'age' => $referral->patient?->age,
                'gender' => $referral->patient?->gender,
            ],
            'treatment_plan' => [
                'sessions_completed' => $referral->sessions_completed_count,
                'sessions_remaining' => $referral->sessions_remaining_count,
            ],
            'active_session' => $activeSession ? [
                'id' => $activeSession->id,
                'session_number' => $activeSession->session_number,
                'started_at' => $activeSession->started_at?->format('Y-m-d H:i'),
                'physiotherapist_name' => $activeSession->physiotherapist?->name,
                'status' => $activeSession->status->value,
            ] : null,
            'sessions' => $sessionsList,
        ];

        if (! $isPhysio) {
            $billingPlan = $referral->billingPlan;

            $ledgerEntries = $referral->ledgerEntries->map(fn (PhysioLedgerEntry $e) => [
                'id' => $e->id,
                'reference_number' => $e->reference_number,
                'transaction_type' => $e->transaction_type->value,
                'transaction_type_label' => $e->transaction_type->label(),
                'amount' => (float) $e->amount,
                'description' => $e->description,
                'transaction_date' => $e->transaction_date?->format('Y-m-d'),
                'payment_method' => $e->payment_method?->value,
                'payment_method_label' => $e->payment_method?->label(),
                'payment_reference' => $e->payment_reference,
                'notes' => $e->notes,
                'created_by' => $e->createdBy?->name ?? 'Staff',
                'received_by' => $e->receivedBy?->name,
                'is_charge' => $e->isCharge(),
                'is_payment' => $e->isPaymentOrCredit(),
                'allocated_amount' => $e->allocated_amount,
                'unallocated_amount' => $e->unallocated_amount,
                'is_reversed' => $e->isReversed(),
                'reversal_reason' => $e->reversal_reason,
            ]);

            $responsePayload['billing_plan'] = [
                'billing_type' => $billingPlan?->billing_type?->value ?? 'per_session',
                'billing_type_label' => $billingPlan?->billing_type?->label() ?? 'Per Session',
                'session_charge' => $billingPlan?->session_charge ? (float) $billingPlan->session_charge : null,
                'package_name' => $billingPlan?->package_name,
                'package_price' => $billingPlan?->package_price ? (float) $billingPlan->package_price : null,
                'included_sessions' => $billingPlan?->included_sessions,
            ];
            $responsePayload['financial_summary'] = [
                'treatment_cost' => $referral->treatment_cost !== null ? (float) $referral->treatment_cost : null,
                'total_charges' => $referral->total_charges,
                'total_payments' => $referral->total_payments,
                'outstanding_balance' => $referral->outstanding_balance,
                'excess_payment' => $referral->excess_payment,
                'available_advance_credit' => $referral->available_advance_credit,
                'payment_status' => $referral->payment_status,
            ];
            $responsePayload['cost_revisions'] = $referral->costRevisions->map(fn ($rev) => [
                'id' => $rev->id,
                'previous_cost' => $rev->previous_cost !== null ? (float) $rev->previous_cost : null,
                'new_cost' => (float) $rev->new_cost,
                'reason' => $rev->reason,
                'changed_by' => $rev->changedBy?->name,
                'created_at' => $rev->created_at?->toIso8601String(),
            ]);
            $responsePayload['treatment_plan']['billing_type'] = $billingPlan?->billing_type?->value ?? 'per_session';
            $responsePayload['treatment_plan']['package_payment_progress'] = $billingPlan && (float) $billingPlan->package_price > 0
                ? min(100, round(($referral->total_payments / (float) $billingPlan->package_price) * 100))
                : null;
            $responsePayload['ledger'] = $ledgerEntries;
        }

        return response()->json($responsePayload);
    }

    /**
     * Start a treatment session.
     */
    public function startSession(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var PhysiotherapyReferral $referral */
        $referral = PhysiotherapyReferral::findOrFail($id);

        $this->authorizeReferralAccess($user, $referral);

        $session = $this->sessionService->startSession($referral, $user);

        return response()->json([
            'message' => "Session #{$session->session_number} started successfully.",
            'session' => [
                'id' => $session->id,
                'session_number' => $session->session_number,
                'started_at' => $session->started_at?->format('Y-m-d H:i'),
                'status' => $session->status->value,
            ],
        ], 201);
    }

    /**
     * Complete an active treatment session.
     */
    public function completeTreatmentSession(Request $request, int $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $isPhysio = $user->isPhysiotherapist();

        if ($isPhysio && $request->has('charge_amount') && $request->input('charge_amount') !== null) {
            abort(403, 'Physiotherapists are not permitted to submit financial charge amounts.');
        }

        $rules = [
            'treatment_performed' => ['required', 'string', 'max:2000'],
            'patient_response' => ['nullable', 'string', 'max:1000'],
            'progress_remarks' => ['nullable', 'string', 'max:1000'],
            'additional_notes' => ['nullable', 'string', 'max:1000'],
            'completed_at' => ['nullable', 'date'],
        ];

        if (! $isPhysio) {
            $rules['charge_amount'] = ['nullable', 'numeric', 'min:0'];
        }

        $validated = $request->validate($rules);

        /** @var PhysioSession $session */
        $session = PhysioSession::with('referral')->findOrFail($sessionId);

        $this->authorizeReferralAccess($user, $session->referral);

        if ($isPhysio && $session->physiotherapist_id !== null && $session->physiotherapist_id !== $user->id) {
            abort(403, 'Unauthorized. You can only complete your own treatment sessions.');
        }

        $completedSession = $this->sessionService->completeSession($session, $validated, $user);

        $sessionPayload = [
            'id' => $completedSession->id,
            'session_number' => $completedSession->session_number,
            'status' => $completedSession->status->value,
            'completed_at' => $completedSession->completed_at?->format('Y-m-d H:i'),
        ];

        if (! $isPhysio) {
            $sessionPayload['charge_amount'] = (float) $completedSession->charge_amount;
        }

        return response()->json([
            'message' => "Session #{$completedSession->session_number} completed successfully.",
            'session' => $sessionPayload,
        ]);
    }

    /**
     * Cancel an active session.
     */
    public function cancelTreatmentSession(Request $request, int $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var PhysioSession $session */
        $session = PhysioSession::with('referral')->findOrFail($sessionId);

        $this->authorizeReferralAccess($user, $session->referral);

        if ($user->isPhysiotherapist() && $session->physiotherapist_id !== null && $session->physiotherapist_id !== $user->id) {
            abort(403, 'Unauthorized. You can only cancel your own treatment sessions.');
        }

        if ($user->isPhysiotherapist() && $session->physiotherapist_id !== null && $session->physiotherapist_id !== $user->id) {
            abort(403, 'Unauthorized. You can only complete your own treatment sessions.');
        }

        $cancelled = $this->sessionService->cancelSession($session, $validated['reason'] ?? null);

        return response()->json([
            'message' => "Session #{$cancelled->session_number} cancelled.",
            'session' => [
                'id' => $cancelled->id,
                'status' => $cancelled->status->value,
            ],
        ]);
    }

    /**
     * Complete overall treatment for a referral.
     */
    public function completeTreatment(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        /** @var PhysiotherapyReferral $referral */
        $referral = PhysiotherapyReferral::findOrFail($id);

        $this->authorizeReferralAccess($user, $referral);

        if ($referral->sessions()->where('status', PhysioSessionStatus::InProgress->value)->exists()) {
            abort(422, 'Cannot complete treatment while a session is still in progress.');
        }

        $completed = $this->referralService->completeTreatment($referral, $validated['remarks'], $user);
        $closed = $this->referralService->closeReferral($completed, $user);

        return response()->json([
            'message' => 'Physiotherapy treatment completed and referral closed.',
            'status' => $closed->status->value,
            'treatment_completed_at' => $closed->treatment_completed_at?->format('Y-m-d H:i'),
            'closed_at' => $closed->closed_at?->format('Y-m-d H:i'),
        ]);
    }

    /**
     * Close a referral.
     */
    public function closeReferral(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var PhysiotherapyReferral $referral */
        $referral = PhysiotherapyReferral::findOrFail($id);

        $this->authorizeReferralAccess($user, $referral);

        if ($referral->status === PhysioReferralStatus::Closed) {
            return response()->json([
                'message' => 'Physiotherapy referral closed successfully.',
                'status' => $referral->status->value,
                'closed_at' => $referral->closed_at?->format('Y-m-d H:i'),
            ]);
        }

        if ($referral->status === PhysioReferralStatus::Cancelled) {
            return response()->json(['message' => 'This referral is already cancelled.'], 422);
        }

        if ($referral->sessions()->where('status', PhysioSessionStatus::InProgress->value)->exists()) {
            return response()->json(['message' => 'Cannot close referral while a treatment session is in progress.'], 422);
        }

        $closed = $this->referralService->closeReferral($referral, $user);

        return response()->json([
            'message' => 'Physiotherapy referral closed successfully.',
            'status' => $closed->status->value,
            'closed_at' => $closed->closed_at?->format('Y-m-d H:i'),
        ]);
    }

    /**
     * Cancel a physiotherapy referral with a recorded reason.
     */
    public function cancelReferral(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        /** @var PhysiotherapyReferral $referral */
        $referral = PhysiotherapyReferral::findOrFail($id);

        $this->authorizeReferralAccess($user, $referral);

        if (in_array($referral->status, [PhysioReferralStatus::Closed, PhysioReferralStatus::Cancelled], true)) {
            return response()->json(['message' => 'Cannot cancel a closed or already cancelled referral.'], 422);
        }

        if ($referral->sessions()->where('status', PhysioSessionStatus::InProgress->value)->exists()) {
            return response()->json(['message' => 'Cannot cancel referral while a treatment session is in progress.'], 422);
        }

        $referral->update([
            'status' => PhysioReferralStatus::Cancelled,
            'completion_notes' => 'Cancelled: '.$validated['reason'],
        ]);

        return response()->json([
            'message' => 'Physiotherapy referral cancelled.',
            'status' => $referral->fresh()->status->value,
        ]);
    }

    /**
     * Record a payment against a referral.
     */
    public function recordPayment(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isPhysiotherapist()) {
            abort(403, 'Physiotherapists are not permitted to record payments.');
        }

        $validated = $request->validate([
            'referral_id' => ['required', 'integer', 'exists:physiotherapy_referrals,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_method' => ['required', 'string', 'in:cash,upi,card,bank_transfer,other'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'payment_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        /** @var PhysiotherapyReferral $referral */
        $referral = PhysiotherapyReferral::findOrFail($validated['referral_id']);

        $this->authorizeReferralAccess($user, $referral);

        $entry = $this->ledgerService->recordPayment($referral, $validated, $user);

        return response()->json([
            'message' => 'Payment recorded successfully.',
            'transaction' => [
                'id' => $entry->id,
                'reference_number' => $entry->reference_number,
                'amount' => (float) $entry->amount,
                'transaction_type' => $entry->transaction_type->value,
                'payment_method' => $entry->payment_method?->value,
                'allocated_amount' => $entry->allocated_amount,
                'unallocated_credit' => $entry->unallocated_amount,
            ],
            'financial_summary' => [
                'total_charges' => $referral->fresh()->total_charges,
                'total_payments' => $referral->fresh()->total_payments,
                'outstanding_balance' => $referral->fresh()->outstanding_balance,
                'available_advance_credit' => $referral->fresh()->available_advance_credit,
                'payment_status' => $referral->fresh()->payment_status,
            ],
        ], 201);
    }

    /**
     * Shared Ledger Endpoint: Referral Ledger or Patient Ledger.
     */
    public function ledger(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isPhysiotherapist()) {
            abort(403, 'Physiotherapists are not permitted to access financial ledgers.');
        }

        $referralId = $request->query('referral_id');
        $patientId = $request->query('patient_id');

        $query = PhysioLedgerEntry::with([
            'patient:id,name,file_number,mobile_number',
            'referral:id,referral_number,patient_id,assigned_physio_id',
            'session:id,session_number',
            'createdBy:id,name',
            'receivedBy:id,name',
            'allocationsAsCharge',
            'allocationsAsPayment',
        ]);

        if ($user->isPhysiotherapist()) {
            $query->whereHas('referral', function ($q) use ($user) {
                $q->where('assigned_physio_id', $user->id)
                    ->orWhereNull('assigned_physio_id');
            });
        }

        if ($referralId) {
            $query->where('referral_id', $referralId);
        } elseif ($patientId) {
            $query->where('patient_id', $patientId);
        }

        $totalCharges = (float) (clone $query)->doesntHave('reversalEntries')->whereIn('transaction_type', [
            PhysioLedgerTransactionType::PackageCharge->value,
            PhysioLedgerTransactionType::SessionCharge->value,
        ])->sum('amount');

        $totalPayments = (float) (clone $query)->doesntHave('reversalEntries')->whereIn('transaction_type', [
            PhysioLedgerTransactionType::PaymentReceived->value,
            PhysioLedgerTransactionType::AdvanceCredit->value,
        ])->sum('amount');

        $entries = $query->orderBy('transaction_date', 'desc')->orderBy('id', 'desc')->paginate(50);

        return response()->json([
            'data' => collect($entries->items())->map(fn (PhysioLedgerEntry $e) => [
                'id' => $e->id,
                'reference_number' => $e->reference_number,
                'referral_id' => $e->referral_id,
                'referral_number' => $e->referral?->referral_number,
                'patient_name' => $e->patient?->name,
                'patient_file_number' => $e->patient?->file_number,
                'transaction_type' => $e->transaction_type->value,
                'transaction_type_label' => $e->transaction_type->label(),
                'amount' => (float) $e->amount,
                'description' => $e->description,
                'transaction_date' => $e->transaction_date?->format('Y-m-d'),
                'payment_method' => $e->payment_method?->value,
                'payment_reference' => $e->payment_reference,
                'notes' => $e->notes,
                'created_by' => $e->createdBy?->name ?? 'Staff',
                'allocated_amount' => $e->allocated_amount,
                'unallocated_amount' => $e->unallocated_amount,
                'is_reversed' => $e->isReversed(),
            ]),
            'meta' => [
                'current_page' => $entries->currentPage(),
                'last_page' => $entries->lastPage(),
                'total' => $entries->total(),
            ],
            'summary' => [
                'total_charges' => $totalCharges,
                'total_payments' => $totalPayments,
                'net_balance' => max(0.0, round($totalCharges - $totalPayments, 2)),
                'available_credit' => max(0.0, round($totalPayments - $totalCharges, 2)),
            ],
        ]);
    }

    /**
     * Physiotherapist Reports: daily sessions, billing & collections, patient-wise summary.
     */
    public function reports(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $isPhysio = $user->isPhysiotherapist();

        $startDate = $request->query('start_date', Carbon::today()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', Carbon::today()->toDateString());

        // Daily Sessions
        $sessionsQuery = PhysioSession::with(['referral.patient:id,name,file_number', 'physiotherapist:id,name'])
            ->whereBetween(DB::raw('DATE(started_at)'), [$startDate, $endDate])
            ->when($isPhysio, fn ($q) => $q->where('physiotherapist_id', $user->id))
            ->orderBy('started_at', 'desc');

        $sessions = $sessionsQuery->get();

        $completedCount = $sessions->where('status', PhysioSessionStatus::Completed)->count();
        $inProgressCount = $sessions->where('status', PhysioSessionStatus::InProgress)->count();

        // Financial Collections within date range (Admin & Receptionist only)
        $totalCollections = null;
        if (! $isPhysio) {
            $paymentsQuery = PhysioLedgerEntry::doesntHave('reversalEntries')
                ->where('transaction_type', PhysioLedgerTransactionType::PaymentReceived->value)
                ->whereBetween('transaction_date', [$startDate, $endDate]);

            $totalCollections = (float) $paymentsQuery->sum('amount');
        }

        // Referral Stats
        $referralsQuery = PhysiotherapyReferral::query()
            ->when($isPhysio, fn ($q) => $q->where('assigned_physio_id', $user->id));

        $totalReferrals = (clone $referralsQuery)->count();
        $activeReferrals = (clone $referralsQuery)->where('status', PhysioReferralStatus::InProgress->value)->count();
        $completedReferrals = (clone $referralsQuery)->where('status', PhysioReferralStatus::TreatmentCompleted->value)->count();
        $closedReferrals = (clone $referralsQuery)->where('status', PhysioReferralStatus::Closed->value)->count();

        $summary = [
            'total_sessions' => $sessions->count(),
            'completed_sessions' => $completedCount,
            'in_progress_sessions' => $inProgressCount,
            'total_referrals' => $totalReferrals,
            'active_referrals' => $activeReferrals,
            'completed_referrals' => $completedReferrals,
            'closed_referrals' => $closedReferrals,
        ];

        if (! $isPhysio) {
            $summary['total_collections'] = $totalCollections;
        }

        return response()->json([
            'date_range' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => $summary,
            'sessions' => $sessions->map(function (PhysioSession $s) use ($isPhysio) {
                $row = [
                    'id' => $s->id,
                    'session_number' => $s->session_number,
                    'date' => $s->started_at?->format('Y-m-d'),
                    'time' => $s->started_at?->format('H:i'),
                    'patient_name' => $s->referral?->patient?->name,
                    'patient_file_number' => $s->referral?->patient?->file_number,
                    'physiotherapist_name' => $s->physiotherapist?->name,
                    'status' => $s->status->value,
                    'session_remark' => $s->progress_remarks ?: ($s->treatment_performed ?: $s->additional_notes),
                    'patient_response' => $s->patient_response,
                ];

                if (! $isPhysio) {
                    $row['charge_amount'] = (float) ($s->charge_amount ?? 0);
                }

                return $row;
            }),
        ]);
    }

    /**
     * Backward-Compatible Legacy Queue: procedure appointments assigned to physio.
     */
    public function queue(Request $request): JsonResponse
    {
        $physio = $request->user();
        $search = $request->query('search');

        $query = Appointment::where(function ($q) use ($physio) {
            $q->where('assigned_physio_id', $physio->id)
                ->orWhereHas('physiotherapyReferrals', function ($rq) use ($physio) {
                    $rq->where(function ($inner) use ($physio) {
                        $inner->whereNull('assigned_physio_id')
                            ->orWhere('assigned_physio_id', $physio->id);
                    });
                });
        })
            ->whereIn('status', [
                AppointmentStatus::Confirmed->value,
                AppointmentStatus::Completed->value,
                AppointmentStatus::CheckedIn->value,
                AppointmentStatus::InConsultation->value,
            ])
            ->with(['patient', 'doctor:id,name', 'physiotherapyReferrals'])
            ->latest('appointment_date');

        if ($search) {
            $s = trim($search);
            $query->whereHas('patient', function ($pq) use ($s) {
                $pq->where('name', 'like', "%{$s}%")
                    ->orWhere('mobile_number', 'like', "%{$s}%")
                    ->orWhere('file_number', 'like', "%{$s}%");
            });
        }

        $appointments = $query->paginate(20);
        $isPhysio = $physio->isPhysiotherapist();

        $data = $isPhysio
            ? collect($appointments->items())->map(fn (Appointment $apt) => [
                'id' => $apt->id,
                'reference' => $apt->reference,
                'patient_id' => $apt->patient_id,
                'doctor_id' => $apt->doctor_id,
                'assigned_physio_id' => $apt->assigned_physio_id,
                'appointment_type' => $apt->appointment_type?->value ?? $apt->appointment_type,
                'appointment_date' => $apt->appointment_date?->format('Y-m-d') ?? (string) $apt->appointment_date,
                'start_time' => $apt->start_time,
                'end_time' => $apt->end_time,
                'status' => $apt->status?->value ?? (string) $apt->status,
                'internal_notes' => $apt->internal_notes,
                'physio_completion_notes' => $apt->physio_completion_notes,
                'checked_in_at' => $apt->checked_in_at?->toIso8601String(),
                'completed_at' => $apt->completed_at?->toIso8601String(),
                'patient' => $apt->patient,
                'doctor' => $apt->doctor,
                'physiotherapy_referrals' => $apt->physiotherapyReferrals->map(fn (PhysiotherapyReferral $r) => [
                    'id' => $r->id,
                    'referral_number' => $r->referral_number,
                    'patient_id' => $r->patient_id,
                    'appointment_id' => $r->appointment_id,
                    'assigned_physio_id' => $r->assigned_physio_id,
                    'referral_date' => $r->referral_date?->format('Y-m-d'),
                    'treatment_instructions' => $r->treatment_instructions,
                    'clinical_remarks' => $r->clinical_remarks,
                    'status' => $r->status?->value ?? (string) $r->status,
                ])->values(),
            ])->values()
            : $appointments->items();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $appointments->currentPage(),
                'last_page' => $appointments->lastPage(),
                'total' => $appointments->total(),
            ],
            'pending_count' => Appointment::where('assigned_physio_id', $physio->id)
                ->where('status', AppointmentStatus::Confirmed->value)
                ->count(),
            'completed_today' => Appointment::where('assigned_physio_id', $physio->id)
                ->where('status', AppointmentStatus::Completed->value)
                ->whereDate('completed_at', today())
                ->count(),
        ]);
    }

    /**
     * Backward-Compatible Legacy Appointment Complete: procedure session marked completed.
     */
    public function completeSession(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'completion_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $physio = $request->user();
        $appointment = Appointment::where('id', $id)
            ->where('assigned_physio_id', $physio->id)
            ->firstOrFail();

        $appointment->update([
            'physio_completion_notes' => $validated['completion_notes'] ?? null,
            'completed_by' => $physio->id,
        ]);

        $this->appointmentService->complete($appointment);

        return response()->json([
            'message' => 'Treatment session marked as completed.',
            'status' => $appointment->fresh()->status->value,
            'completed_at' => $appointment->fresh()->completed_at?->toDateTimeString(),
        ]);
    }

    /**
     * Export physiotherapy ledger transactions to Excel (Admin, Super Admin, Receptionist only).
     */
    public function exportLedger(Request $request, PhysioLedgerExportService $exportService): BinaryFileResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->isPhysiotherapist()) {
            abort(403, 'Physiotherapists are not permitted to export financial ledger data.');
        }

        $validated = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
        ]);

        $fromDate = $validated['from_date'];
        $toDate = $validated['to_date'];

        $filePath = $exportService->generateXlsx($fromDate, $toDate);
        $filename = "physio-ledger-{$fromDate}-to-{$toDate}.xlsx";

        return response()->download($filePath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
