<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PhysioLedgerTransactionType;
use App\Models\PhysioLedgerEntry;
use App\Models\PhysioPaymentAllocation;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PhysioLedgerService
{
    /**
     * Generate unique sequential ledger transaction reference.
     * Format: TXN-YYYY-0001
     */
    public function generateReferenceNumber(): string
    {
        $year = Carbon::now()->year;
        $prefix = "TXN-{$year}-";

        $latest = PhysioLedgerEntry::where('reference_number', 'like', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();

        if (! $latest || ! $latest->reference_number) {
            return $prefix.'0001';
        }

        $parts = explode('-', $latest->reference_number);
        $lastSeq = isset($parts[2]) ? (int) $parts[2] : 0;
        $nextSeq = str_pad((string) ($lastSeq + 1), 4, '0', STR_PAD_LEFT);

        return $prefix.$nextSeq;
    }

    /**
     * Record a payment against a specific physiotherapy referral.
     */
    public function recordPayment(PhysiotherapyReferral $referral, array $data, User $user): PhysioLedgerEntry
    {
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Payment amount must be greater than zero.',
            ]);
        }

        return DB::transaction(function () use ($referral, $data, $amount, $user) {
            if (! empty($data['idempotency_key'])) {
                $existing = PhysioLedgerEntry::where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing->fresh(['allocationsAsPayment']);
                }
            }

            $paymentMethod = $data['payment_method'] ?? PaymentMethod::Cash->value;

            $entry = PhysioLedgerEntry::create([
                'patient_id' => $referral->patient_id,
                'referral_id' => $referral->id,
                'transaction_type' => PhysioLedgerTransactionType::PaymentReceived,
                'amount' => $amount,
                'description' => $data['description'] ?? 'Payment received via '.strtoupper($paymentMethod),
                'transaction_date' => $data['payment_date'] ?? Carbon::today()->toDateString(),
                'reference_number' => $this->generateReferenceNumber(),
                'payment_method' => $paymentMethod,
                'payment_reference' => $data['payment_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'created_by' => $user->id,
                'received_by' => $data['received_by'] ?? $user->id,
            ]);

            // Allocate this payment against any outstanding unpaid charges on legacy referrals only
            if ($referral->treatment_cost === null) {
                $this->allocatePaymentToOutstandingCharges($entry);
            }

            return $entry->fresh(['allocationsAsPayment']);
        });
    }

    /**
     * Allocate a payment entry against unallocated charges on the same referral.
     */
    public function allocatePaymentToOutstandingCharges(PhysioLedgerEntry $paymentEntry): void
    {
        $charges = PhysioLedgerEntry::where('referral_id', $paymentEntry->referral_id)
            ->whereIn('transaction_type', [
                PhysioLedgerTransactionType::PackageCharge->value,
                PhysioLedgerTransactionType::SessionCharge->value,
            ])
            ->whereNull('reversed_entry_id')
            ->whereDoesntHave('reversalEntries')
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $remainingPayment = (float) $paymentEntry->amount - (float) $paymentEntry->allocationsAsPayment()->sum('allocated_amount');

        foreach ($charges as $charge) {
            if ($remainingPayment <= 0.001) {
                break;
            }

            $alreadyAllocated = (float) $charge->allocationsAsCharge()->sum('allocated_amount');
            $chargeBalance = max(0.0, (float) $charge->amount - $alreadyAllocated);

            if ($chargeBalance > 0.001) {
                $allocatedAmount = min($remainingPayment, $chargeBalance);

                PhysioPaymentAllocation::create([
                    'payment_entry_id' => $paymentEntry->id,
                    'charge_entry_id' => $charge->id,
                    'allocated_amount' => $allocatedAmount,
                    'created_by' => $paymentEntry->created_by,
                ]);

                $remainingPayment -= $allocatedAmount;
            }
        }
    }

    /**
     * Allocate available unallocated credits/payments to a newly created charge entry.
     */
    public function allocateAvailableCreditToCharge(PhysioLedgerEntry $chargeEntry): void
    {
        $payments = PhysioLedgerEntry::where('referral_id', $chargeEntry->referral_id)
            ->whereIn('transaction_type', [
                PhysioLedgerTransactionType::PaymentReceived->value,
                PhysioLedgerTransactionType::AdvanceCredit->value,
            ])
            ->whereNull('reversed_entry_id')
            ->whereDoesntHave('reversalEntries')
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $remainingCharge = (float) $chargeEntry->amount - (float) $chargeEntry->allocationsAsCharge()->sum('allocated_amount');

        foreach ($payments as $payment) {
            if ($remainingCharge <= 0.001) {
                break;
            }

            $alreadyAllocated = (float) $payment->allocationsAsPayment()->sum('allocated_amount');
            $availableCredit = max(0.0, (float) $payment->amount - $alreadyAllocated);

            if ($availableCredit > 0.001) {
                $allocatedAmount = min($remainingCharge, $availableCredit);

                PhysioPaymentAllocation::create([
                    'payment_entry_id' => $payment->id,
                    'charge_entry_id' => $chargeEntry->id,
                    'allocated_amount' => $allocatedAmount,
                    'created_by' => $chargeEntry->created_by,
                ]);

                $remainingCharge -= $allocatedAmount;
            }
        }
    }

    /**
     * Reverse a posted transaction with audit reason.
     */
    public function reverseTransaction(PhysioLedgerEntry $entry, string $reason, User $user): PhysioLedgerEntry
    {
        return DB::transaction(function () use ($entry, $reason, $user) {
            $entry = PhysioLedgerEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->reversed_entry_id || $entry->reversalEntries()->exists()) {
                throw ValidationException::withMessages([
                    'transaction' => 'This transaction has already been reversed.',
                ]);
            }

            if ($entry->transaction_type === PhysioLedgerTransactionType::Reversal) {
                throw ValidationException::withMessages([
                    'transaction' => 'Cannot reverse a reversal transaction.',
                ]);
            }

            // Delete allocations involving this entry
            PhysioPaymentAllocation::where('payment_entry_id', $entry->id)
                ->orWhere('charge_entry_id', $entry->id)
                ->delete();

            $reversal = PhysioLedgerEntry::create([
                'patient_id' => $entry->patient_id,
                'referral_id' => $entry->referral_id,
                'session_id' => $entry->session_id,
                'transaction_type' => PhysioLedgerTransactionType::Reversal,
                'amount' => $entry->amount,
                'description' => "Reversal of {$entry->reference_number}: {$reason}",
                'transaction_date' => Carbon::today()->toDateString(),
                'reference_number' => $this->generateReferenceNumber(),
                'notes' => $reason,
                'created_by' => $user->id,
                'reversed_entry_id' => $entry->id,
                'reversal_reason' => $reason,
            ]);

            // Re-allocate any remaining valid payments against remaining valid charges on legacy referrals only
            if ($entry->referral && $entry->referral->treatment_cost === null) {
                $remainingPayments = PhysioLedgerEntry::where('referral_id', $entry->referral_id)
                    ->whereIn('transaction_type', [
                        PhysioLedgerTransactionType::PaymentReceived->value,
                        PhysioLedgerTransactionType::AdvanceCredit->value,
                    ])
                    ->where('id', '!=', $entry->id)
                    ->whereNull('reversed_entry_id')
                    ->whereDoesntHave('reversalEntries')
                    ->orderBy('transaction_date', 'asc')
                    ->get();

                foreach ($remainingPayments as $p) {
                    $this->allocatePaymentToOutstandingCharges($p);
                }
            }

            return $reversal;
        });
    }
}
