<?php

namespace App\Services;

use App\Enums\AppointmentCollectionStage;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\PaymentMethod;
use App\Enums\ReminderResponse;
use App\Models\Appointment;
use App\Models\AppointmentStatusHistory;
use App\Models\Doctor;
use App\Models\User;
use App\Models\WhatsAppMessageLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentService
{
    public function __construct(
        private readonly AppointmentReferenceService $referenceService,
        private readonly AppointmentAvailabilityService $availabilityService,
        private readonly AppointmentStatusService $statusService,
        private readonly AppointmentPaymentService $paymentService
    ) {}

    /**
     * Create a new appointment with full validation and concurrency protection.
     *
     * @param array{
     *     patient_id: int,
     *     doctor_id: int,
     *     appointment_type: string,
     *     appointment_date: string,
     *     start_time: string,
     *     end_time: string,
     *     internal_notes?: string|null,
     *     patient_notes?: string|null,
     * } $data
     */
    public function create(array $data): Appointment
    {
        return DB::transaction(function () use ($data) {
            $doctor = Doctor::findOrFail($data['doctor_id']);
            $date = Carbon::parse($data['appointment_date']);

            // Re-validate availability inside the transaction with a lock
            Appointment::where('doctor_id', $doctor->id)
                ->whereDate('appointment_date', $date->toDateString())
                ->lockForUpdate()
                ->get();

            $validation = $this->availabilityService->validateSlot(
                $doctor,
                $date,
                $data['start_time'],
                $data['end_time']
            );

            if (! $validation['valid']) {
                throw new \RuntimeException($validation['reason']);
            }

            $reference = $this->referenceService->generate();
            $appointmentType = AppointmentType::from($data['appointment_type']);
            $billing = $this->paymentService->resolveInitialBilling($doctor, $appointmentType);

            $appointment = Appointment::create([
                'reference' => $reference,
                'patient_id' => $data['patient_id'],
                'doctor_id' => $doctor->id,
                'appointment_type' => $data['appointment_type'],
                'appointment_date' => $date->toDateString(),
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'consultation_fee' => $billing['consultation_fee'],
                'payment_status' => $billing['payment_status'],
                'paid_amount' => $billing['paid_amount'],
                'status' => AppointmentStatus::PendingConfirmation->value,
                'reminder_response' => ReminderResponse::NotApplicable->value,
                'internal_notes' => $data['internal_notes'] ?? null,
                'patient_notes' => $data['patient_notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            AppointmentStatusHistory::create([
                'appointment_id' => $appointment->id,
                'from_status' => null,
                'to_status' => AppointmentStatus::PendingConfirmation->value,
                'changed_by' => Auth::id(),
                'reason' => 'Appointment created.',
            ]);

            return $appointment;
        });
    }

    /**
     * Create a receptionist-booked appointment (Status: Confirmed immediately).
     *
     * @param array{
     *     patient_id: int,
     *     doctor_id: int,
     *     appointment_type: string,
     *     appointment_date: string,
     *     start_time: string,
     *     end_time: string,
     *     assigned_physio_id?: int|null,
     *     internal_notes?: string|null,
     *     send_whatsapp?: bool,
     * } $data
     */
    public function createReceptionistAppointment(array $data, ?int $userId = null): Appointment
    {
        $userId = $userId ?? Auth::id();

        return DB::transaction(function () use ($data, $userId) {
            $doctor = Doctor::where('is_active', true)->findOrFail($data['doctor_id']);
            $date = Carbon::parse($data['appointment_date']);

            // Re-validate availability inside the transaction with a lock
            Appointment::where('doctor_id', $doctor->id)
                ->whereDate('appointment_date', $date->toDateString())
                ->lockForUpdate()
                ->get();

            $validation = $this->availabilityService->validateSlot(
                $doctor,
                $date,
                $data['start_time'],
                $data['end_time']
            );

            if (! $validation['valid']) {
                throw new \RuntimeException($validation['reason']);
            }

            $reference = $this->referenceService->generate();
            $appointmentType = AppointmentType::from($data['appointment_type']);
            $billing = $this->paymentService->resolveInitialBilling($doctor, $appointmentType);

            $appointment = Appointment::create([
                'reference' => $reference,
                'patient_id' => $data['patient_id'],
                'doctor_id' => $doctor->id,
                'assigned_physio_id' => $data['assigned_physio_id'] ?? null,
                'appointment_type' => $data['appointment_type'],
                'appointment_date' => $date->toDateString(),
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'consultation_fee' => $billing['consultation_fee'],
                'payment_status' => $billing['payment_status'],
                'paid_amount' => $billing['paid_amount'],
                'status' => AppointmentStatus::Confirmed->value,
                'reminder_response' => ReminderResponse::NotApplicable->value,
                'internal_notes' => $data['internal_notes'] ?? null,
                'created_by' => $userId,
                'confirmed_by' => $userId,
                'confirmed_at' => Carbon::now(),
            ]);

            if (! empty($data['collect_payment'])) {
                if ($appointmentType !== AppointmentType::NewRegistration) {
                    throw ValidationException::withMessages([
                        'collect_payment' => ['Consultation payment collection is only permitted for New Registration appointments.'],
                    ]);
                }

                if ((float) $billing['consultation_fee'] > 0) {
                    if (empty($data['payment_method'])) {
                        throw ValidationException::withMessages([
                            'payment_method' => ['Payment method is required when collecting consultation fee at booking.'],
                        ]);
                    }

                    $collector = $userId ? User::findOrFail($userId) : null;
                    if (! $collector) {
                        throw ValidationException::withMessages([
                            'collector' => ['Authenticated collecting staff user is required to record payment.'],
                        ]);
                    }

                    $this->paymentService->recordConsultationPayment(
                        appointment: $appointment,
                        collector: $collector,
                        stage: AppointmentCollectionStage::Booking,
                        paymentMethod: PaymentMethod::from($data['payment_method']),
                        referenceNumber: $data['payment_reference'] ?? null,
                        idempotencyKey: $data['idempotency_key'] ?? null,
                        notes: $data['payment_notes'] ?? null
                    );

                    $appointment->refresh();
                }
            }

            AppointmentStatusHistory::create([
                'appointment_id' => $appointment->id,
                'from_status' => null,
                'to_status' => AppointmentStatus::Confirmed->value,
                'changed_by' => $userId,
                'reason' => 'Receptionist-created appointment (auto-confirmed).',
            ]);

            // Handle WhatsApp notification if requested
            if (! empty($data['send_whatsapp'])) {
                $patient = $appointment->patient;
                $phone = $patient?->mobile_number;

                if ($phone) {
                    WhatsAppMessageLog::create([
                        'appointment_id' => $appointment->id,
                        'message_type' => 'confirmation',
                        'recipient_phone' => $phone,
                        'wa_message_id' => 'WA-REC-'.bin2hex(random_bytes(6)),
                        'status' => 'sent',
                        'payload' => json_encode([
                            'reference' => $reference,
                            'patient_name' => $patient->name,
                            'doctor_name' => $doctor->name,
                            'date' => $date->toDateString(),
                            'time' => $data['start_time'],
                        ]),
                    ]);
                }
            }

            return $appointment;
        });
    }

    /**
     * Reschedule an appointment with full availability re-check.
     *
     * @param array{
     *     appointment_date: string,
     *     start_time: string,
     *     end_time: string,
     * } $data
     */
    public function reschedule(Appointment $appointment, array $data): Appointment
    {
        return DB::transaction(function () use ($appointment, $data) {
            if (! in_array($appointment->status, [AppointmentStatus::PendingConfirmation, AppointmentStatus::Confirmed, AppointmentStatus::NoShow], true)) {
                throw new \RuntimeException("Appointments with status '{$appointment->status->value}' cannot be rescheduled.");
            }

            $doctor = $appointment->doctor;
            $date = Carbon::parse($data['appointment_date']);

            Appointment::where('doctor_id', $doctor->id)
                ->whereDate('appointment_date', $date->toDateString())
                ->lockForUpdate()
                ->get();

            $validation = $this->availabilityService->validateSlot(
                $doctor,
                $date,
                $data['start_time'],
                $data['end_time'],
                $appointment->id
            );

            if (! $validation['valid']) {
                throw new \RuntimeException($validation['reason']);
            }

            $previousDate = $appointment->appointment_date->toDateString();
            $previousStart = $appointment->start_time;
            $fromStatus = $appointment->status->value;
            $toStatus = $appointment->status === AppointmentStatus::NoShow
                ? AppointmentStatus::Confirmed->value
                : $appointment->status->value;

            $appointment->update([
                'appointment_date' => $date->toDateString(),
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'status' => $toStatus,
            ]);

            AppointmentStatusHistory::create([
                'appointment_id' => $appointment->id,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'changed_by' => Auth::id(),
                'reason' => "Rescheduled from {$previousDate} {$previousStart} to {$date->toDateString()} {$data['start_time']}.",
            ]);

            return $appointment->fresh();
        });
    }

    public function confirm(Appointment $appointment): void
    {
        $this->statusService->transition($appointment, AppointmentStatus::Confirmed);
    }

    public function reject(Appointment $appointment, string $reason): void
    {
        $this->statusService->transition($appointment, AppointmentStatus::Rejected, $reason);
    }

    public function cancel(Appointment $appointment, string $reason): void
    {
        $this->statusService->transition($appointment, AppointmentStatus::Cancelled, $reason);
    }

    public function complete(Appointment $appointment): void
    {
        $this->statusService->transition($appointment, AppointmentStatus::Completed);
    }
}
