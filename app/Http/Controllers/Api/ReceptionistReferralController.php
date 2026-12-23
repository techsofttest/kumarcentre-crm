<?php

namespace App\Http\Controllers\Api;

use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\PhysioBillingPlan;
use App\Models\PhysioCostRevision;
use App\Models\PhysioLedgerEntry;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\PhysioLedgerService;
use App\Services\PhysioReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReceptionistReferralController extends Controller
{
    public function __construct(
        protected PhysioReferralService $referralService
    ) {}

    /**
     * Create a new physiotherapy referral from Reception / Admin.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var User $creator */
        $creator = $request->user();

        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'appointment_id' => ['nullable', 'integer', 'exists:appointments,id'],
            'referring_doctor_id' => ['nullable', 'integer', 'exists:doctors,id'],
            'referred_by' => ['nullable', 'string', 'max:255'],
            'assigned_physio_id' => ['nullable', 'integer', 'exists:users,id'],
            'referral_date' => ['nullable', 'date'],
            'treatment_instructions' => ['required', 'string', 'max:2000'],
            'treatment_cost' => ['required', 'numeric', 'min:0'],
            'clinical_remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($validated['assigned_physio_id'])) {
            $physio = User::where('id', $validated['assigned_physio_id'])
                ->where('role', UserRole::Physiotherapist->value)
                ->where('is_active', true)
                ->first();
            if (! $physio) {
                return response()->json(['message' => 'Selected user is not an active physiotherapist.'], 422);
            }
        }

        if (! empty($validated['appointment_id'])) {
            $existing = PhysiotherapyReferral::where('appointment_id', $validated['appointment_id'])->first();
            if ($existing) {
                return response()->json([
                    'message' => 'A physiotherapy referral already exists for this appointment.',
                ], 422);
            }
        }

        $referral = $this->referralService->createReferral($validated, $creator);

        return response()->json([
            'message' => "Physiotherapy referral {$referral->referral_number} created successfully.",
            'referral' => [
                'id' => $referral->id,
                'referral_number' => $referral->referral_number,
                'patient_id' => $referral->patient_id,
                'patient_name' => $referral->patient?->name,
                'assigned_physiotherapist' => $referral->assignedPhysiotherapist?->name,
                'status' => $referral->status->value,
                'status_label' => $referral->status->label(),
                'total_charges' => $referral->total_charges,
                'total_payments' => $referral->total_payments,
                'outstanding_balance' => $referral->outstanding_balance,
            ],
        ], 201);
    }

    /**
     * List all physiotherapy referrals for Receptionist / Admin view.
     */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $status = $request->query('status');

        $query = PhysiotherapyReferral::with([
            'patient:id,name,file_number,mobile_number',
            'referringDoctor:id,name',
            'assignedPhysiotherapist:id,name',
            'billingPlan',
        ]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('referral_number', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('mobile_number', 'like', "%{$search}%")
                            ->orWhere('file_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($status === 'completed') {
            $query->whereIn('status', [
                PhysioReferralStatus::TreatmentCompleted->value,
                PhysioReferralStatus::Closed->value,
            ]);
        } elseif ($status) {
            $query->where('status', $status);
        }

        $referrals = $query->latest('id')->paginate(20);

        return response()->json([
            'data' => collect($referrals->items())->map(fn (PhysiotherapyReferral $r) => [
                'id' => $r->id,
                'referral_number' => $r->referral_number ?? "PR-{$r->id}",
                'patient' => [
                    'id' => $r->patient?->id,
                    'name' => $r->patient?->name,
                    'file_number' => $r->patient?->file_number,
                    'mobile_number' => $r->patient?->mobile_number,
                ],
                'referral_date' => $r->referral_date?->format('Y-m-d') ?? $r->created_at?->format('Y-m-d'),
                'referring_doctor' => $r->referringDoctor?->name ?? $r->referred_by ?? 'Dr. Sasikumar',
                'assigned_physiotherapist' => $r->assignedPhysiotherapist?->name ?? 'Unassigned',
                'status' => $r->status?->value ?? 'new',
                'status_label' => $r->status?->label() ?? 'New Referral',
                'treatment_instructions' => $r->treatment_instructions,
                'billing_model' => $r->billingPlan?->billing_type?->label() ?? 'Per Session',
                'total_charges' => $r->total_charges,
                'total_payments' => $r->total_payments,
                'outstanding_balance' => $r->outstanding_balance,
                'sessions_completed' => $r->sessions_completed_count,
            ]),
            'meta' => [
                'current_page' => $referrals->currentPage(),
                'last_page' => $referrals->lastPage(),
                'total' => $referrals->total(),
            ],
        ]);
    }

    /**
     * Assign or reassign a physiotherapist to an existing referral.
     */
    public function assignPhysiotherapist(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'assigned_physio_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $physio = User::where('id', $validated['assigned_physio_id'])
            ->where('role', UserRole::Physiotherapist->value)
            ->where('is_active', true)
            ->first();

        if (! $physio) {
            return response()->json(['message' => 'Selected user is not an active physiotherapist.'], 422);
        }

        $referral = PhysiotherapyReferral::findOrFail($id);
        $referral->update(['assigned_physio_id' => $physio->id]);

        return response()->json([
            'message' => "Physiotherapist {$physio->name} assigned to referral.",
            'assigned_physio_id' => $physio->id,
            'assigned_physiotherapist' => $physio->name,
        ]);
    }

    /**
     * Configure or update the billing plan for an existing referral.
     */
    public function configureBillingPlan(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isPhysiotherapist()) {
            return response()->json([
                'message' => 'Unauthorized. Physiotherapists are not permitted to configure billing plans.',
            ], 403);
        }

        $validated = $request->validate([
            'billing_type' => ['required', 'string', 'in:per_session,package'],
            'session_charge' => ['required_if:billing_type,per_session', 'nullable', 'numeric', 'min:0'],
            'package_name' => ['nullable', 'string', 'max:255'],
            'package_price' => ['required_if:billing_type,package', 'nullable', 'numeric', 'min:0'],
            'included_sessions' => ['required_if:billing_type,package', 'nullable', 'integer', 'min:1'],
        ]);

        $referral = PhysiotherapyReferral::with(['billingPlan', 'ledgerEntries'])->findOrFail($id);

        if ($referral->ledgerEntries()->exists() && $referral->billingPlan && $referral->billingPlan->billing_type->value !== $validated['billing_type']) {
            return response()->json([
                'message' => 'Cannot change billing type after financial transactions have been recorded.',
            ], 422);
        }

        $billingPlan = DB::transaction(function () use ($referral, $validated, $user) {
            $plan = PhysioBillingPlan::updateOrCreate(
                ['referral_id' => $referral->id],
                [
                    'billing_type' => $validated['billing_type'],
                    'session_charge' => $validated['billing_type'] === 'per_session' ? ($validated['session_charge'] ?? 0) : null,
                    'package_name' => $validated['billing_type'] === 'package' ? ($validated['package_name'] ?? 'Physiotherapy Package') : null,
                    'package_price' => $validated['billing_type'] === 'package' ? ($validated['package_price'] ?? 0) : null,
                    'included_sessions' => $validated['billing_type'] === 'package' ? ($validated['included_sessions'] ?? 1) : null,
                ]
            );

            if ($validated['billing_type'] === 'package' && (float) ($validated['package_price'] ?? 0) > 0) {
                $hasPackageCharge = $referral->ledgerEntries()
                    ->where('transaction_type', PhysioLedgerTransactionType::PackageCharge->value)
                    ->doesntHave('reversalEntries')
                    ->exists();

                if (! $hasPackageCharge) {
                    $ledgerService = app(PhysioLedgerService::class);
                    $charge = PhysioLedgerEntry::create([
                        'patient_id' => $referral->patient_id,
                        'referral_id' => $referral->id,
                        'transaction_type' => PhysioLedgerTransactionType::PackageCharge,
                        'amount' => (float) $validated['package_price'],
                        'description' => "Package Plan: {$plan->package_name} ({$plan->included_sessions} sessions)",
                        'transaction_date' => now()->toDateString(),
                        'reference_number' => $ledgerService->generateReferenceNumber(),
                        'created_by' => $user->id,
                    ]);
                    $ledgerService->allocateAvailableCreditToCharge($charge);
                }
            }

            if ($referral->status === PhysioReferralStatus::AwaitingBilling) {
                $referral->update(['status' => PhysioReferralStatus::New->value]);
            }

            return $plan;
        });

        return response()->json([
            'message' => 'Billing plan configured successfully.',
            'referral_status' => $referral->fresh()->status->value,
            'billing_plan' => [
                'billing_type' => $billingPlan->billing_type->value,
                'billing_type_label' => $billingPlan->billing_type->label(),
                'session_charge' => $billingPlan->session_charge !== null ? (float) $billingPlan->session_charge : null,
                'package_name' => $billingPlan->package_name,
                'package_price' => $billingPlan->package_price !== null ? (float) $billingPlan->package_price : null,
                'included_sessions' => $billingPlan->included_sessions,
            ],
        ]);
    }

    /**
     * Revise the agreed treatment cost for a referral (Admin, Receptionist, Doctor only).
     */
    public function reviseCost(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isPhysiotherapist()) {
            return response()->json(['message' => 'Unauthorized. Physiotherapists cannot modify treatment costs.'], 403);
        }

        $validated = $request->validate([
            'new_cost' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($id, $validated, $user) {
            $referral = PhysiotherapyReferral::whereKey($id)->lockForUpdate()->firstOrFail();
            $previousCost = $referral->treatment_cost !== null ? (float) $referral->treatment_cost : null;
            $newCost = round((float) $validated['new_cost'], 2);

            $revision = PhysioCostRevision::create([
                'referral_id' => $referral->id,
                'previous_cost' => $previousCost,
                'new_cost' => $newCost,
                'reason' => $validated['reason'],
                'changed_by' => $user->id,
            ]);

            $referral->update(['treatment_cost' => $newCost]);

            return [$referral->fresh(['ledgerEntries']), $revision->load('changedBy:id,name')];
        });

        [$referral, $revision] = $result;

        return response()->json([
            'message' => 'Treatment cost revised successfully.',
            'treatment_cost' => (float) $referral->treatment_cost,
            'total_charges' => $referral->total_charges,
            'total_payments' => $referral->total_payments,
            'outstanding_balance' => $referral->outstanding_balance,
            'excess_payment' => $referral->excess_payment,
            'revision' => [
                'id' => $revision->id,
                'previous_cost' => $revision->previous_cost !== null ? (float) $revision->previous_cost : null,
                'new_cost' => (float) $revision->new_cost,
                'reason' => $revision->reason,
                'changed_by' => $revision->changedBy?->name,
                'created_at' => $revision->created_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Record a refund for excess payment (Admin, Receptionist only).
     */
    public function recordRefund(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isPhysiotherapist()) {
            return response()->json([
                'message' => 'Unauthorized. Physiotherapists are not permitted to record refunds.',
            ], 403);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', 'in:cash,upi,card,bank_transfer,other'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'refund_date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $entry = DB::transaction(function () use ($id, $validated, $user) {
            if (! empty($validated['idempotency_key'])) {
                $existing = PhysioLedgerEntry::where('idempotency_key', $validated['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            $referral = PhysiotherapyReferral::with('ledgerEntries')->whereKey($id)->lockForUpdate()->firstOrFail();
            $netCollected = $referral->total_payments;
            $amount = round((float) $validated['amount'], 2);

            if ($amount > $netCollected) {
                abort(422, "Refund amount (₹{$amount}) exceeds available net collections (₹{$netCollected}).");
            }

            $ledgerService = app(PhysioLedgerService::class);

            return PhysioLedgerEntry::create([
                'patient_id' => $referral->patient_id,
                'referral_id' => $referral->id,
                'transaction_type' => PhysioLedgerTransactionType::Refund,
                'amount' => $amount,
                'payment_method' => $validated['payment_method'],
                'payment_reference' => $validated['payment_reference'] ?? null,
                'description' => 'Refund: '.$validated['reason'],
                'transaction_date' => $validated['refund_date'] ?? now()->toDateString(),
                'reference_number' => $ledgerService->generateReferenceNumber(),
                'idempotency_key' => $validated['idempotency_key'] ?? null,
                'created_by' => $user->id,
                'received_by' => $user->id,
            ]);
        });

        return response()->json([
            'message' => 'Refund recorded successfully.',
            'transaction' => [
                'id' => $entry->id,
                'reference_number' => $entry->reference_number,
                'amount' => (float) $entry->amount,
            ],
        ], 201);
    }

    /**
     * Allocate excess payment as patient credit (Admin, Receptionist only).
     */
    public function allocateCredit(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isPhysiotherapist()) {
            return response()->json([
                'message' => 'Unauthorized. Physiotherapists are not permitted to allocate patient credit.',
            ], 403);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'credit_date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $entry = DB::transaction(function () use ($id, $validated, $user) {
            $referral = PhysiotherapyReferral::with('ledgerEntries')->whereKey($id)->lockForUpdate()->firstOrFail();
            $excess = $referral->excess_payment;
            $amount = round((float) $validated['amount'], 2);

            if ($amount > $excess) {
                abort(422, "Credit amount (₹{$amount}) exceeds available excess payment (₹{$excess}).");
            }

            $ledgerService = app(PhysioLedgerService::class);

            return PhysioLedgerEntry::create([
                'patient_id' => $referral->patient_id,
                'referral_id' => $referral->id,
                'transaction_type' => PhysioLedgerTransactionType::AdvanceCredit,
                'amount' => $amount,
                'description' => 'Patient Credit Retained: '.$validated['reason'],
                'transaction_date' => $validated['credit_date'] ?? now()->toDateString(),
                'reference_number' => $ledgerService->generateReferenceNumber(),
                'idempotency_key' => $validated['idempotency_key'] ?? null,
                'created_by' => $user->id,
            ]);
        });

        return response()->json([
            'message' => 'Patient credit allocated successfully.',
            'transaction' => [
                'id' => $entry->id,
                'reference_number' => $entry->reference_number,
                'amount' => (float) $entry->amount,
            ],
        ], 201);
    }

    /**
     * Get list of active physiotherapists for assignment dropdown.
     */
    public function physiotherapists(): JsonResponse
    {
        $physios = User::where('role', UserRole::Physiotherapist)
            ->where('is_active', true)
            ->select('id', 'name', 'email', 'mobile_number')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $physios,
        ]);
    }
}
