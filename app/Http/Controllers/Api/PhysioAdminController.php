<?php

namespace App\Http\Controllers\Api;

use App\Enums\PhysioReferralStatus;
use App\Http\Controllers\Controller;
use App\Models\PhysiotherapyReferral;
use App\Models\PhysioVisit;
use App\Models\User;
use App\Services\PhysioSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PhysioAdminController extends Controller
{
    public function __construct(
        private readonly PhysioSessionService $sessionService
    ) {}

    /**
     * Physiotherapy Admin Queue: Search patients/referrals, view checked-in waiting list & active sessions.
     */
    public function queue(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $search = trim((string) $request->query('search', ''));

        $referralsQuery = PhysiotherapyReferral::with([
            'patient:id,name,file_number,mobile_number',
            'referringDoctor:id,name',
            'assignedPhysiotherapist:id,name',
            'activeVisit',
            'activeSession',
        ])
            ->whereNotIn('status', [PhysioReferralStatus::Closed->value, PhysioReferralStatus::Cancelled->value]);

        if ($user->isPhysiotherapist()) {
            $referralsQuery->where('assigned_physio_id', $user->id);
        }

        if ($search !== '') {
            $referralsQuery->where(function ($q) use ($search) {
                $q->where('referral_number', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('mobile_number', 'like', "%{$search}%")
                            ->orWhere('file_number', 'like', "%{$search}%");
                    });
            });
        }

        $referrals = $referralsQuery->orderBy('created_at', 'desc')->limit(50)->get();

        $waitingVisitsQuery = PhysioVisit::with([
            'patient:id,name,file_number,mobile_number',
            'referral:id,referral_number,treatment_instructions,status',
            'physiotherapist:id,name',
        ])
            ->where('status', 'checked_in');

        if ($user->isPhysiotherapist()) {
            $waitingVisitsQuery->where('physiotherapist_id', $user->id);
        }

        $waitingVisits = $waitingVisitsQuery->orderBy('checked_in_at', 'asc')->get();

        $inProgressVisitsQuery = PhysioVisit::with([
            'patient:id,name,file_number,mobile_number',
            'referral:id,referral_number,treatment_instructions,status',
            'physiotherapist:id,name',
            'session:id,physio_visit_id,session_number,started_at,status',
        ])
            ->where('status', 'in_progress');

        if ($user->isPhysiotherapist()) {
            $inProgressVisitsQuery->where('physiotherapist_id', $user->id);
        }

        $inProgressVisits = $inProgressVisitsQuery->orderBy('started_at', 'desc')->get();

        return response()->json([
            'referrals' => $referrals->map(fn (PhysiotherapyReferral $r) => [
                'id' => $r->id,
                'referral_number' => $r->referral_number ?? "PR-{$r->id}",
                'patient' => $r->patient,
                'referring_doctor' => $r->referringDoctor?->name ?? $r->referred_by,
                'assigned_physio_id' => $r->assigned_physio_id,
                'assigned_physiotherapist' => $r->assignedPhysiotherapist?->name,
                'treatment_instructions' => $r->treatment_instructions,
                'status' => $r->status?->value,
                'status_label' => $r->status?->label(),
                'visit_status' => $r->activeVisit?->status ?? 'not_checked_in',
                'active_visit_id' => $r->activeVisit?->id,
                'checked_in_at' => $r->activeVisit?->checked_in_at?->toIso8601String(),
                'sessions_completed' => $r->sessions_completed_count,
            ]),
            'waiting_visits' => $waitingVisits,
            'in_progress_visits' => $inProgressVisits,
        ]);
    }

    /**
     * Check in a patient for an active physiotherapy referral (Physiotherapy Admin only).
     */
    public function checkIn(Request $request, int $referralId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $visit = DB::transaction(function () use ($referralId, $user) {
            $referral = PhysiotherapyReferral::whereKey($referralId)->lockForUpdate()->firstOrFail();

            if ($user->isPhysiotherapist() && (int) $referral->assigned_physio_id !== (int) $user->id) {
                abort(403, 'You are not authorized to check in a patient for another physiotherapist\'s referral.');
            }

            if (in_array($referral->status, [PhysioReferralStatus::Closed, PhysioReferralStatus::Cancelled], true)) {
                abort(422, 'Cannot check in a patient for a closed or cancelled referral.');
            }

            if (! $referral->assigned_physio_id) {
                abort(422, 'Cannot check in before a physiotherapist is assigned to this referral.');
            }

            $existingActive = PhysioVisit::where('referral_id', $referral->id)
                ->whereIn('status', ['checked_in', 'in_progress'])
                ->first();

            if ($existingActive) {
                abort(422, 'Patient is already checked in or has a session in progress for this referral.');
            }

            return PhysioVisit::create([
                'referral_id' => $referral->id,
                'patient_id' => $referral->patient_id,
                'physiotherapist_id' => $referral->assigned_physio_id,
                'status' => 'checked_in',
                'checked_in_at' => now(),
                'checked_in_by' => $user->id,
            ]);
        });

        return response()->json([
            'message' => 'Patient checked in to Physiotherapy waiting queue.',
            'visit' => $visit->load(['patient:id,name,file_number,mobile_number', 'physiotherapist:id,name']),
        ], 201);
    }

    /**
     * Start a treatment session for a checked-in visit (Physiotherapy Admin only).
     */
    public function startSession(Request $request, int $visitId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $result = DB::transaction(function () use ($visitId, $user) {
            $visit = PhysioVisit::with('referral')->whereKey($visitId)->lockForUpdate()->firstOrFail();

            if ($user->isPhysiotherapist() && (int) $visit->referral?->assigned_physio_id !== (int) $user->id) {
                abort(403, 'You are not authorized to start a session for another physiotherapist\'s referral.');
            }

            if ($visit->status !== 'checked_in') {
                abort(422, 'Treatment session can only be started for a checked-in patient.');
            }

            $session = $this->sessionService->startSession($visit->referral, $user);
            $session->update(['physio_visit_id' => $visit->id]);

            $visit->update([
                'status' => 'in_progress',
                'started_at' => now(),
            ]);

            return [$visit->fresh(), $session];
        });

        [$visit, $session] = $result;

        return response()->json([
            'message' => "Treatment Session #{$session->session_number} started and assigned to physiotherapist.",
            'visit' => $visit,
            'session' => $user->isPhysiotherapist()
                ? [
                    'id' => $session->id,
                    'referral_id' => $session->referral_id,
                    'physio_visit_id' => $session->physio_visit_id,
                    'session_number' => $session->session_number,
                    'physiotherapist_id' => $session->physiotherapist_id,
                    'started_by' => $session->started_by,
                    'started_at' => $session->started_at,
                    'status' => $session->status?->value ?? $session->status,
                ]
                : $session,
        ], 201);
    }
}
