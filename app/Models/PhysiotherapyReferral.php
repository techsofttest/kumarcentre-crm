<?php

namespace App\Models;

use App\Enums\PhysioBillingType;
use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Enums\PhysioSessionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PhysiotherapyReferral extends Model
{
    use HasFactory;

    protected $fillable = [
        'referral_number',
        'patient_id',
        'appointment_id',
        'consultation_id',
        'referring_doctor_id',
        'referred_by',
        'assigned_physio_id',
        'referral_date',
        'treatment_instructions',
        'treatment_cost',
        'clinical_remarks',
        'status', // new, in_progress, treatment_completed, closed, cancelled
        'completion_notes',
        'treatment_completed_at',
        'completed_at',
        'completed_by',
        'closed_at',
        'closed_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'referral_date' => 'date:Y-m-d',
            'treatment_cost' => 'decimal:2',
            'status' => PhysioReferralStatus::class,
            'treatment_completed_at' => 'datetime',
            'completed_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }

    public function referringDoctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'referring_doctor_id');
    }

    public function assignedPhysiotherapist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_physio_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function billingPlan(): HasOne
    {
        return $this->hasOne(PhysioBillingPlan::class, 'referral_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(PhysioSession::class, 'referral_id')->orderBy('session_number', 'asc');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(PhysioVisit::class, 'referral_id')->orderBy('checked_in_at', 'desc');
    }

    public function activeVisit(): HasOne
    {
        return $this->hasOne(PhysioVisit::class, 'referral_id')
            ->whereIn('status', ['checked_in', 'in_progress'])
            ->latest('checked_in_at');
    }

    public function physioAppointments(): HasMany
    {
        return $this->hasMany(PhysioAppointment::class, 'referral_id')
            ->orderBy('appointment_date', 'desc')
            ->orderBy('start_time', 'desc');
    }

    public function activeSession(): HasOne
    {
        return $this->hasOne(PhysioSession::class, 'referral_id')
            ->where('status', PhysioSessionStatus::InProgress->value);
    }

    public function completedSessions(): HasMany
    {
        return $this->hasMany(PhysioSession::class, 'referral_id')
            ->where('status', PhysioSessionStatus::Completed->value);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(PhysioLedgerEntry::class, 'referral_id')
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc');
    }

    public function costRevisions(): HasMany
    {
        return $this->hasMany(PhysioCostRevision::class, 'referral_id')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');
    }

    /**
     * Financial Calculations derived dynamically from agreed treatment_cost (when set) or ledger entries.
     */
    public function getTotalChargesAttribute(): float
    {
        if ($this->treatment_cost !== null) {
            return max(0.0, round((float) $this->treatment_cost, 2));
        }

        // Sum active (non-reversed) charges (package + session) and debit adjustments minus discounts
        $entries = $this->ledgerEntries->filter(fn (PhysioLedgerEntry $e) => ! $e->isReversed());

        $packageCharges = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::PackageCharge)->sum('amount');
        $sessionCharges = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::SessionCharge)->sum('amount');
        $adjustments = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::Adjustment)->sum('amount');
        $discounts = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::Discount)->sum('amount');

        return max(0.0, round(($packageCharges + $sessionCharges + $adjustments) - $discounts, 2));
    }

    public function getTotalPaymentsAttribute(): float
    {
        $entries = $this->ledgerEntries->filter(fn (PhysioLedgerEntry $e) => ! $e->isReversed());

        $payments = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::PaymentReceived)->sum('amount');
        $advance = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::AdvanceCredit)->sum('amount');
        $refunds = (float) $entries->where('transaction_type', PhysioLedgerTransactionType::Refund)->sum('amount');

        return max(0.0, round(($payments + $advance) - $refunds, 2));
    }

    public function getOutstandingBalanceAttribute(): float
    {
        return max(0.0, round($this->total_charges - $this->total_payments, 2));
    }

    public function getAvailableAdvanceCreditAttribute(): float
    {
        return max(0.0, round($this->total_payments - $this->total_charges, 2));
    }

    public function getExcessPaymentAttribute(): float
    {
        return max(0.0, round($this->total_payments - $this->total_charges, 2));
    }

    public function getSessionsCompletedCountAttribute(): int
    {
        return $this->sessions()->where('status', PhysioSessionStatus::Completed->value)->count();
    }

    public function getSessionsRemainingCountAttribute(): ?int
    {
        $plan = $this->billingPlan;
        if (! $plan || $plan->billing_type !== PhysioBillingType::Package || ! $plan->included_sessions) {
            return null;
        }

        $completed = $this->sessions_completed_count;

        return max(0, $plan->included_sessions - $completed);
    }

    public function getPaymentStatusAttribute(): string
    {
        $charges = $this->total_charges;
        $payments = $this->total_payments;

        if ($charges <= 0) {
            return $payments > 0 ? 'Advance Credit' : 'Unpaid';
        }

        if ($payments >= $charges) {
            return 'Paid';
        }

        if ($payments > 0) {
            return 'Partial';
        }

        return 'Unpaid';
    }
}
