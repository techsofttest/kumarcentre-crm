<?php

namespace App\Services;

use App\Enums\PhysioBillingType;
use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Models\PhysioBillingPlan;
use App\Models\PhysioCostRevision;
use App\Models\PhysioLedgerEntry;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PhysioReferralService
{
    public function __construct(
        protected PhysioLedgerService $ledgerService
    ) {}

    /**
     * Generate a unique sequential referral reference number.
     * Format: PR-YYYY-0001
     */
    public function generateReferralNumber(): string
    {
        $year = Carbon::now()->year;
        $prefix = "PR-{$year}-";

        $latest = PhysiotherapyReferral::where('referral_number', 'like', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->first();

        if (! $latest || ! $latest->referral_number) {
            return $prefix.'0001';
        }

        $parts = explode('-', $latest->referral_number);
        $lastSeq = isset($parts[2]) ? (int) $parts[2] : 0;
        $nextSeq = str_pad((string) ($lastSeq + 1), 4, '0', STR_PAD_LEFT);

        return $prefix.$nextSeq;
    }

    /**
     * Create a new physiotherapy referral with associated billing plan and optional initial ledger entry.
     */
    public function createReferral(array $data, User $creator): PhysiotherapyReferral
    {
        return DB::transaction(function () use ($data, $creator) {
            $referralNumber = $this->generateReferralNumber();

            $referral = PhysiotherapyReferral::create([
                'referral_number' => $referralNumber,
                'patient_id' => $data['patient_id'],
                'appointment_id' => $data['appointment_id'] ?? null,
                'consultation_id' => $data['consultation_id'] ?? null,
                'referring_doctor_id' => $data['referring_doctor_id'] ?? null,
                'referred_by' => $data['referred_by'] ?? null,
                'assigned_physio_id' => $data['assigned_physio_id'] ?? null,
                'referral_date' => $data['referral_date'] ?? Carbon::today()->toDateString(),
                'treatment_instructions' => $data['treatment_instructions'],
                'clinical_remarks' => $data['clinical_remarks'] ?? null,
                'treatment_cost' => isset($data['treatment_cost']) ? round((float) $data['treatment_cost'], 2) : null,
                'status' => PhysioReferralStatus::New,
                'created_by' => $creator->id,
            ]);

            if (isset($data['treatment_cost'])) {
                PhysioCostRevision::create([
                    'referral_id' => $referral->id,
                    'previous_cost' => null,
                    'new_cost' => round((float) $data['treatment_cost'], 2),
                    'reason' => 'Initial agreed treatment cost',
                    'changed_by' => $creator->id,
                ]);
            }

            // Create Billing Plan
            $billingType = $data['billing_type'] ?? PhysioBillingType::PerSession->value;
            $billingPlan = PhysioBillingPlan::create([
                'referral_id' => $referral->id,
                'billing_type' => $billingType,
                'session_charge' => $billingType === PhysioBillingType::PerSession->value ? ($data['session_charge'] ?? null) : null,
                'package_name' => $billingType === PhysioBillingType::Package->value ? ($data['package_name'] ?? 'Physiotherapy Treatment Package') : null,
                'package_price' => $billingType === PhysioBillingType::Package->value ? ($data['package_price'] ?? 0) : null,
                'included_sessions' => $billingType === PhysioBillingType::Package->value ? ($data['included_sessions'] ?? 10) : null,
                'created_by' => $creator->id,
            ]);

            // If Package Billing, generate the package charge once upon creation
            if ($billingPlan->isPackage() && (float) $billingPlan->package_price > 0) {
                $packageCharge = PhysioLedgerEntry::create([
                    'patient_id' => $referral->patient_id,
                    'referral_id' => $referral->id,
                    'transaction_type' => PhysioLedgerTransactionType::PackageCharge,
                    'amount' => $billingPlan->package_price,
                    'description' => "Fixed Package Charge: {$billingPlan->package_name} ({$billingPlan->included_sessions} sessions)",
                    'transaction_date' => $referral->referral_date ?? Carbon::today()->toDateString(),
                    'reference_number' => $this->ledgerService->generateReferenceNumber(),
                    'created_by' => $creator->id,
                ]);

                // Auto-allocate any available advance credit for this referral
                $this->ledgerService->allocateAvailableCreditToCharge($packageCharge);
            }

            return $referral->fresh(['billingPlan', 'patient', 'referringDoctor', 'assignedPhysiotherapist']);
        });
    }

    /**
     * Complete physiotherapy treatment for a referral.
     */
    public function completeTreatment(PhysiotherapyReferral $referral, string $remarks, User $user): PhysiotherapyReferral
    {
        if ($referral->status === PhysioReferralStatus::Closed) {
            throw ValidationException::withMessages([
                'status' => 'Cannot complete treatment on an already closed referral.',
            ]);
        }

        $referral->update([
            'status' => PhysioReferralStatus::TreatmentCompleted,
            'completion_notes' => $remarks,
            'treatment_completed_at' => Carbon::now(),
            'completed_at' => Carbon::now(),
            'completed_by' => $user->id,
        ]);

        return $referral->fresh();
    }

    /**
     * Close a referral. Does not write off or settle outstanding financial balances.
     */
    public function closeReferral(PhysiotherapyReferral $referral, User $user): PhysiotherapyReferral
    {
        $referral->update([
            'status' => PhysioReferralStatus::Closed,
            'closed_at' => Carbon::now(),
            'closed_by' => $user->id,
        ]);

        return $referral->fresh();
    }
}
