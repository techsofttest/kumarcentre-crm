<?php

namespace App\Services;

use App\Enums\AppointmentCollectionStage;
use App\Enums\AppointmentPaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentCheckInService
{
    public const LATE_CHECK_IN_WARNING = 'The scheduled appointment time has passed. Are you sure you want to check in this patient?';

    public function __construct(
        private readonly AppointmentStatusService $statusService,
        private readonly AppointmentPaymentService $paymentService
    ) {}

    /**
     * Determine dynamically whether an appointment is a No Show without modifying the database.
     */
    public function isDynamicNoShow(Appointment $appointment, ?Carbon $now = null): bool
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $today = ($now ?? Carbon::now($tz))->copy()->timezone($tz)->startOfDay();

        if ($appointment->status !== AppointmentStatus::Confirmed) {
            return false;
        }

        if ($appointment->checked_in_at !== null || $appointment->consultation_completed_at !== null) {
            return false;
        }

        $completedConsultation = $appointment->relationLoaded('consultation')
            ? ($appointment->consultation?->completed_at !== null)
            : $appointment->consultation()->whereNotNull('completed_at')->exists();

        if ($completedConsultation) {
            return false;
        }

        $appointmentDate = Carbon::parse($appointment->appointment_date->format('Y-m-d'), $tz)->startOfDay();

        return $appointmentDate->lt($today);
    }

    /**
     * Validate check-in eligibility using the application's configured timezone.
     *
     * @return array{eligible: bool, reason: string|null, check_in_type: string|null, requires_late_confirmation: bool, warning_message: string|null}
     */
    public function validateEligibility(Appointment $appointment, ?Carbon $now = null): array
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $current = ($now ?? Carbon::now($tz))->copy()->timezone($tz);
        $today = $current->copy()->startOfDay();

        if ($appointment->status === AppointmentStatus::Cancelled) {
            return $this->ineligible('Cancelled appointments cannot be checked in.');
        }

        if ($appointment->status === AppointmentStatus::Rejected) {
            return $this->ineligible('Rejected appointments cannot be checked in.');
        }

        if ($appointment->status === AppointmentStatus::Completed
            || $appointment->consultation_completed_at !== null
            || $appointment->consultation()->whereNotNull('completed_at')->exists()) {
            return $this->ineligible('Completed consultations cannot be checked in.');
        }

        if ($appointment->status === AppointmentStatus::CheckedIn || $appointment->checked_in_at !== null) {
            return $this->ineligible('Patient has already been checked in for this appointment.');
        }

        if ($appointment->status === AppointmentStatus::NoShow) {
            return $this->ineligible('No Show appointments cannot be checked in directly. Please reschedule the appointment.');
        }

        if ($appointment->status !== AppointmentStatus::Confirmed) {
            return $this->ineligible('Only confirmed appointments can be checked in.');
        }

        $appointmentDate = Carbon::parse($appointment->appointment_date->format('Y-m-d'), $tz)->startOfDay();

        if ($appointmentDate->lt($today)) {
            return $this->ineligible('Previous-day appointments cannot be checked in and are classified as No Show.');
        }

        if ($appointmentDate->gt($today)) {
            return $this->ineligible('Patients can only be checked in on the scheduled appointment date.');
        }

        $scheduledStart = Carbon::parse(
            $appointmentDate->format('Y-m-d').' '.$appointment->start_time,
            $tz
        );

        $paymentSummary = $this->buildPaymentEligibility($appointment);

        if ($current->lte($scheduledStart)) {
            return array_merge([
                'eligible' => true,
                'reason' => null,
                'check_in_type' => 'on_time',
                'requires_late_confirmation' => false,
                'warning_message' => null,
            ], $paymentSummary);
        }

        return array_merge([
            'eligible' => true,
            'reason' => null,
            'check_in_type' => 'late',
            'requires_late_confirmation' => true,
            'warning_message' => self::LATE_CHECK_IN_WARNING,
        ], $paymentSummary);
    }

    /**
     * Perform atomic check-in (and consultation payment if pending) inside a database transaction with row locking.
     *
     * @param  array{payment_method?: string|null, reference_number?: string|null, idempotency_key?: string|null, notes?: string|null}|null  $paymentData
     * @return array{requires_confirmation: bool, check_in_type: string|null, warning_message: string|null, requires_payment: bool, appointment: Appointment}
     */
    public function checkIn(
        int $appointmentId,
        ?User $actor,
        bool $confirmLate = false,
        ?string $remarks = null,
        ?array $paymentData = null
    ): array {
        return DB::transaction(function () use ($appointmentId, $actor, $confirmLate, $remarks, $paymentData) {
            /** @var Appointment $appointment */
            $appointment = Appointment::whereKey($appointmentId)->lockForUpdate()->firstOrFail();

            $eligibility = $this->validateEligibility($appointment);

            if (! $eligibility['eligible']) {
                throw ValidationException::withMessages([
                    'appointment' => [$eligibility['reason']],
                ]);
            }

            if ($eligibility['requires_late_confirmation'] && ! $confirmLate) {
                return [
                    'requires_confirmation' => true,
                    'check_in_type' => 'late',
                    'warning_message' => $eligibility['warning_message'],
                    'requires_payment' => $eligibility['requires_payment'],
                    'appointment' => $appointment->loadMissing('payments.collectedBy:id,name'),
                ];
            }

            $requiresPayment = $appointment->requiresConsultationPayment();

            if ($requiresPayment) {
                if (empty($paymentData['payment_method'])) {
                    throw ValidationException::withMessages([
                        'payment_method' => ['Full consultation fee payment is required before completing check-in.'],
                    ]);
                }

                if (! $actor) {
                    throw ValidationException::withMessages([
                        'collector' => ['Authenticated collecting staff user is required to record payment.'],
                    ]);
                }

                $this->paymentService->recordConsultationPayment(
                    appointment: $appointment,
                    collector: $actor,
                    stage: AppointmentCollectionStage::CheckIn,
                    paymentMethod: PaymentMethod::from($paymentData['payment_method']),
                    referenceNumber: $paymentData['reference_number'] ?? null,
                    idempotencyKey: $paymentData['idempotency_key'] ?? null,
                    notes: $paymentData['notes'] ?? null
                );

                $appointment->refresh();
            } elseif ($paymentData !== null && ! empty($paymentData['payment_method'])) {
                throw ValidationException::withMessages([
                    'payment' => ['Consultation payment is not required or has already been collected for this appointment.'],
                ]);
            }

            $cleanRemarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null;

            $this->statusService->transition(
                $appointment,
                AppointmentStatus::CheckedIn,
                $cleanRemarks
            );

            $appointment->update([
                'checked_in_at' => now(),
                'checked_in_by' => $actor?->id,
                'check_in_type' => $eligibility['check_in_type'],
                'check_in_remarks' => $cleanRemarks,
            ]);

            return [
                'requires_confirmation' => false,
                'check_in_type' => $eligibility['check_in_type'],
                'warning_message' => null,
                'requires_payment' => false,
                'appointment' => $appointment->fresh(['checkedInBy:id,name', 'payments.collectedBy:id,name']),
            ];
        });
    }

    /**
     * Build payment context for check-in eligibility responses.
     *
     * @return array{appointment_type: string, consultation_fee: string, paid_amount: string, outstanding_amount: string, payment_status: string, payment_status_label: string, requires_payment: bool}
     */
    private function buildPaymentEligibility(Appointment $appointment): array
    {
        $isEligibleType = $appointment->appointment_type === AppointmentType::NewRegistration;
        $fee = $isEligibleType ? max(0.0, round((float) $appointment->consultation_fee, 2)) : 0.0;
        $paid = $isEligibleType ? max(0.0, round((float) $appointment->paid_amount, 2)) : 0.0;
        $paymentStatus = $appointment->payment_status ?? ($fee > 0 ? AppointmentPaymentStatus::Pending : AppointmentPaymentStatus::NotRequired);
        $outstanding = $isEligibleType && $paymentStatus === AppointmentPaymentStatus::Pending
            ? max(0.0, round($fee - $paid, 2))
            : 0.0;

        return [
            'appointment_type' => $appointment->appointment_type?->value ?? (string) $appointment->appointment_type,
            'consultation_fee' => number_format($fee, 2, '.', ''),
            'paid_amount' => number_format($paid, 2, '.', ''),
            'outstanding_amount' => number_format($outstanding, 2, '.', ''),
            'payment_status' => $paymentStatus->value,
            'payment_status_label' => $paymentStatus->label(),
            'requires_payment' => $appointment->requiresConsultationPayment(),
        ];
    }

    /**
     * @return array{eligible: false, reason: string, check_in_type: null, requires_late_confirmation: false, warning_message: null}
     */
    private function ineligible(string $reason): array
    {
        return [
            'eligible' => false,
            'reason' => $reason,
            'check_in_type' => null,
            'requires_late_confirmation' => false,
            'warning_message' => null,
        ];
    }
}
