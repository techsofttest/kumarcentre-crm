<?php

namespace App\Services;

use App\Enums\PhysioAppointmentStatus;
use App\Enums\PhysioReferralStatus;
use App\Enums\PhysioSessionStatus;
use App\Models\PhysioAppointment;
use App\Models\PhysioSession;
use App\Models\PhysiotherapyReferral;
use App\Models\PhysioVisit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PhysioSessionService
{
    public function __construct(
        protected PhysioLedgerService $ledgerService
    ) {}

    /**
     * Start a new treatment session for a referral.
     */
    public function startSession(PhysiotherapyReferral $referral, User $initiatedBy): PhysioSession
    {
        return DB::transaction(function () use ($referral, $initiatedBy) {
            $referral = PhysiotherapyReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();

            if (! $referral->assigned_physio_id) {
                throw ValidationException::withMessages([
                    'assigned_physio_id' => 'Cannot start a treatment session before a physiotherapist is assigned to this referral.',
                ]);
            }

            if ($referral->status === PhysioReferralStatus::AwaitingBilling) {
                throw ValidationException::withMessages([
                    'billing_plan' => 'Cannot start a treatment session while the referral is awaiting billing configuration.',
                ]);
            }

            if ($referral->status === PhysioReferralStatus::Closed || $referral->status === PhysioReferralStatus::Cancelled) {
                throw ValidationException::withMessages([
                    'referral' => 'Cannot start a session on a closed or cancelled referral.',
                ]);
            }

            // Prevent duplicate active session on same referral
            $hasActive = $referral->sessions()
                ->where('status', PhysioSessionStatus::InProgress->value)
                ->exists();

            if ($hasActive) {
                throw ValidationException::withMessages([
                    'session' => 'An active treatment session is already in progress for this referral.',
                ]);
            }

            $nextSessionNumber = (int) $referral->sessions()->max('session_number') + 1;

            $session = PhysioSession::create([
                'referral_id' => $referral->id,
                'session_number' => $nextSessionNumber,
                'physiotherapist_id' => $referral->assigned_physio_id,
                'started_by' => $initiatedBy->id,
                'started_at' => Carbon::now(),
                'status' => PhysioSessionStatus::InProgress,
            ]);

            // Update referral status to InProgress if it was New or Pending
            if (in_array($referral->status, [PhysioReferralStatus::New, PhysioReferralStatus::Pending], true)) {
                $referral->update(['status' => PhysioReferralStatus::InProgress]);
            }

            return $session->fresh(['physiotherapist']);
        });
    }

    /**
     * Complete an active treatment session and apply appropriate billing rules.
     */
    public function completeSession(PhysioSession $session, array $data, User $physio): PhysioSession
    {
        return DB::transaction(function () use ($session, $data) {
            $session = PhysioSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($session->status !== PhysioSessionStatus::InProgress) {
                throw ValidationException::withMessages([
                    'session' => 'Only in-progress sessions can be marked as completed.',
                ]);
            }

            $referral = $session->referral()->with('billingPlan')->lockForUpdate()->first();
            $billingPlan = $referral->billingPlan;

            $completedAt = isset($data['completed_at']) ? Carbon::parse($data['completed_at']) : Carbon::now();

            $session->update([
                'completed_at' => $completedAt,
                'treatment_performed' => $data['treatment_performed'] ?? 'Standard Physiotherapy Protocol',
                'patient_response' => $data['patient_response'] ?? null,
                'progress_remarks' => $data['progress_remarks'] ?? null,
                'additional_notes' => $data['additional_notes'] ?? null,
                'status' => PhysioSessionStatus::Completed,
            ]);

            if ($session->physio_appointment_id) {
                PhysioAppointment::where('id', $session->physio_appointment_id)->update([
                    'status' => PhysioAppointmentStatus::Completed->value,
                    'completed_at' => $completedAt,
                ]);
            }

            if ($session->physio_visit_id) {
                PhysioVisit::where('id', $session->physio_visit_id)->update([
                    'status' => 'completed',
                    'completed_at' => $completedAt,
                ]);
            }

            // Sessions track treatment progress only and do not generate individual SessionCharge entries.
            $session->update(['charge_amount' => 0]);

            return $session->fresh(['physiotherapist', 'referral']);
        });
    }

    /**
     * Cancel an in-progress session.
     */
    public function cancelSession(PhysioSession $session, ?string $reason = null): PhysioSession
    {
        return DB::transaction(function () use ($session, $reason) {
            $session = PhysioSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($session->status !== PhysioSessionStatus::InProgress) {
                throw ValidationException::withMessages([
                    'session' => 'Only in-progress sessions can be cancelled. Completed sessions cannot be cancelled.',
                ]);
            }

            $session->update([
                'status' => PhysioSessionStatus::Cancelled,
                'additional_notes' => $reason ? "Cancelled: {$reason}" : 'Cancelled',
            ]);

            return $session->fresh();
        });
    }
}
