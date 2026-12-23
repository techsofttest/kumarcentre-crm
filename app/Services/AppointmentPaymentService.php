<?php

namespace App\Services;

use App\Enums\AppointmentCollectionStage;
use App\Enums\AppointmentPaymentStatus;
use App\Enums\AppointmentType;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\AppointmentPayment;
use App\Models\Doctor;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentPaymentService
{
    /**
     * Determine initial fee snapshot and payment status from doctor configuration and appointment type.
     *
     * @return array{consultation_fee: string, payment_status: string, paid_amount: string}
     */
    public function resolveInitialBilling(Doctor $doctor, AppointmentType $appointmentType): array
    {
        if ($appointmentType !== AppointmentType::NewRegistration) {
            return [
                'consultation_fee' => '0.00',
                'payment_status' => AppointmentPaymentStatus::NotRequired->value,
                'paid_amount' => '0.00',
            ];
        }

        $fee = max(0.0, round((float) ($doctor->consultation_fee ?? 0), 2));
        $formattedFee = number_format($fee, 2, '.', '');

        return [
            'consultation_fee' => $formattedFee,
            'payment_status' => $fee > 0
                ? AppointmentPaymentStatus::Pending->value
                : AppointmentPaymentStatus::NotRequired->value,
            'paid_amount' => '0.00',
        ];
    }

    /**
     * Generate a concurrency-safe consultation payment transaction number.
     * Format: CPAY-YYYY-0001
     */
    public function generateTransactionNumber(): string
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $year = Carbon::now($tz)->year;
        $prefix = "CPAY-{$year}-";

        $latest = AppointmentPayment::where('transaction_number', 'like', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();

        if (! $latest || ! $latest->transaction_number) {
            return $prefix.'0001';
        }

        $parts = explode('-', $latest->transaction_number);
        $lastSeq = isset($parts[2]) ? (int) $parts[2] : 0;
        $nextSeq = str_pad((string) ($lastSeq + 1), 4, '0', STR_PAD_LEFT);

        return $prefix.$nextSeq;
    }

    /**
     * Record a full consultation fee payment against an eligible New Registration appointment.
     */
    public function recordConsultationPayment(
        Appointment $appointment,
        User $collector,
        AppointmentCollectionStage $stage,
        PaymentMethod $paymentMethod,
        ?string $referenceNumber = null,
        ?string $idempotencyKey = null,
        ?string $notes = null
    ): AppointmentPayment {
        return DB::transaction(function () use (
            $appointment,
            $collector,
            $stage,
            $paymentMethod,
            $referenceNumber,
            $idempotencyKey,
            $notes
        ) {
            /** @var Appointment $lockedAppointment */
            $lockedAppointment = Appointment::whereKey($appointment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $cleanIdempotencyKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
                ? trim($idempotencyKey)
                : null;

            if ($cleanIdempotencyKey !== null) {
                $existingByKey = AppointmentPayment::where('idempotency_key', $cleanIdempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingByKey) {
                    if ($existingByKey->appointment_id !== $lockedAppointment->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => ['Idempotency key has already been used for another appointment.'],
                        ]);
                    }

                    return $existingByKey->fresh(['collectedBy:id,name']);
                }
            }

            if ($lockedAppointment->appointment_type !== AppointmentType::NewRegistration) {
                throw ValidationException::withMessages([
                    'appointment' => ['Consultation payment collection is only permitted for New Registration appointments.'],
                ]);
            }

            $storedFee = round((float) $lockedAppointment->consultation_fee, 2);
            if ($storedFee <= 0) {
                throw ValidationException::withMessages([
                    'appointment' => ['This appointment has no payable consultation fee.'],
                ]);
            }

            if ($lockedAppointment->payment_status === AppointmentPaymentStatus::Paid
                || round((float) $lockedAppointment->paid_amount, 2) >= $storedFee
                || AppointmentPayment::where('appointment_id', $lockedAppointment->id)->exists()) {
                throw ValidationException::withMessages([
                    'appointment' => ['Consultation fee has already been collected for this appointment.'],
                ]);
            }

            $tz = config('app.timezone', 'Asia/Kolkata');
            $formattedFee = number_format($storedFee, 2, '.', '');
            $cleanReference = $referenceNumber !== null && trim($referenceNumber) !== ''
                ? trim($referenceNumber)
                : null;
            $cleanNotes = $notes !== null && trim($notes) !== ''
                ? trim($notes)
                : null;

            $payment = AppointmentPayment::create([
                'appointment_id' => $lockedAppointment->id,
                'patient_id' => $lockedAppointment->patient_id,
                'doctor_id' => $lockedAppointment->doctor_id,
                'collected_by' => $collector->id,
                'transaction_number' => $this->generateTransactionNumber(),
                'amount' => $formattedFee,
                'payment_method' => $paymentMethod->value,
                'reference_number' => $cleanReference,
                'collection_stage' => $stage->value,
                'idempotency_key' => $cleanIdempotencyKey,
                'paid_at' => Carbon::now($tz),
                'notes' => $cleanNotes,
            ]);

            $lockedAppointment->update([
                'paid_amount' => $formattedFee,
                'payment_status' => AppointmentPaymentStatus::Paid->value,
            ]);

            return $payment->fresh(['collectedBy:id,name']);
        });
    }
}
