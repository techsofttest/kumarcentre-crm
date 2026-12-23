<?php

use App\Enums\AppointmentCollectionStage;
use App\Enums\AppointmentPaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\PaymentMethod;
use App\Enums\PhysioReferralStatus;
use App\Enums\ReminderResponse;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentPayment;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\PhysiotherapyReferral;
use App\Models\Specialization;
use App\Models\User;
use App\Services\AppointmentPaymentService;
use App\Services\PhysioLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function setupConsultationFixture(string|float $fee = '500.00', bool $showOnPublic = true): array
{
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $doctorUser = User::factory()->create(['role' => UserRole::Doctor, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);

    $spec = Specialization::create(['name' => 'Orthopedic & Spine Rehabilitation', 'is_active' => true]);
    $doctor = Doctor::create([
        'user_id' => $doctorUser->id,
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $spec->id,
        'mobile_number' => '+919840012345',
        'default_appointment_duration' => 30,
        'consultation_fee' => $fee,
        'is_active' => true,
        'show_on_public_booking' => $showOnPublic,
    ]);

    for ($day = 1; $day <= 6; $day++) {
        DoctorSchedule::create([
            'doctor_id' => $doctor->id,
            'day_of_week' => $day,
            'is_working' => true,
            'period_start' => '09:00:00',
            'period_end' => '17:00:00',
        ]);
    }

    $patient = Patient::create([
        'name' => 'Anjali Nair',
        'mobile_number' => '+919847112345',
        'file_number' => 'FILE-1001',
    ]);

    return compact('admin', 'receptionist', 'doctorUser', 'physio', 'spec', 'doctor', 'patient');
}

test('admin can create and update doctor consultation fee while invalid or unauthorized attempts are rejected', function () {
    $fx = setupConsultationFixture('350.00');

    // Default doctor fee is 0.00 when omitted
    $defaultDoc = Doctor::create([
        'name' => 'Dr. Default Zero',
        'specialization_id' => $fx['spec']->id,
        'mobile_number' => '+919840000000',
        'default_appointment_duration' => 15,
        'is_active' => true,
    ]);
    expect((string) $defaultDoc->fresh()->consultation_fee)->toBe('0.00');

    Sanctum::actingAs($fx['admin']);

    // Create with fee
    $created = $this->postJson('/api/v1/admin/doctors', [
        'name' => 'Dr. Fee Test',
        'specialization_id' => $fx['spec']->id,
        'mobile_number' => '+919840099999',
        'default_appointment_duration' => 30,
        'consultation_fee' => 750,
    ])->assertCreated();
    expect($created->json('data.consultation_fee'))->toBe('750.00');

    // Update fee
    $this->patchJson("/api/v1/admin/doctors/{$fx['doctor']->id}", [
        'consultation_fee' => 650.50,
    ])->assertOk()->assertJsonPath('data.consultation_fee', '650.50');

    // Reject negative fee
    $this->patchJson("/api/v1/admin/doctors/{$fx['doctor']->id}", [
        'consultation_fee' => -50,
    ])->assertStatus(422);

    // Admin list returns fee
    $this->getJson('/api/v1/admin/doctors')
        ->assertOk()
        ->assertJsonFragment(['consultation_fee' => '650.50']);

    // Receptionist cannot update doctor fee (403)
    Sanctum::actingAs($fx['receptionist']);
    $this->patchJson("/api/v1/admin/doctors/{$fx['doctor']->id}", [
        'consultation_fee' => 100,
    ])->assertStatus(403);
});

test('fee snapshot immutability, appointment type eligibility, and public privacy rules are enforced', function () {
    $fx = setupConsultationFixture('500.00', true);
    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    // Public doctors & slots never expose consultation_fee
    $pubDoctors = $this->getJson('/api/v1/public/doctors')->assertOk();
    expect($pubDoctors->json('data.0'))->not->toHaveKey('consultation_fee');

    $pubSlots = $this->getJson("/api/v1/public/doctors/{$fx['doctor']->id}/slots?date={$bookingDate}")->assertOk();
    expect($pubSlots->json())->not->toHaveKey('consultation_fee');

    // Public New Registration snapshots fee internally without exposing it
    $pubBooking = $this->postJson('/api/v1/public/bookings', [
        'name' => 'Public Walkin',
        'mobile_number' => '9876501122',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $fx['doctor']->id,
        'appointment_date' => $bookingDate,
        'start_time' => '09:00',
    ])->assertCreated();

    expect($pubBooking->json('appointment'))->not->toHaveKeys(['consultation_fee', 'payment_status', 'paid_amount']);
    $pubAppt = Appointment::where('reference', $pubBooking->json('reference'))->firstOrFail();
    expect((string) $pubAppt->consultation_fee)->toBe('500.00')
        ->and($pubAppt->payment_status)->toBe(AppointmentPaymentStatus::Pending)
        ->and((string) $pubAppt->paid_amount)->toBe('0.00')
        ->and($pubAppt->status)->toBe(AppointmentStatus::PendingConfirmation);

    // Changing doctor fee later does NOT mutate existing appointment snapshot
    $fx['doctor']->update(['consultation_fee' => '900.00']);
    expect((string) $pubAppt->fresh()->consultation_fee)->toBe('500.00');

    // Receptionist books existing patient (with file_number) as new_registration -> gets new 900.00 fee
    Sanctum::actingAs($fx['receptionist']);
    $existingAsNew = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:30',
        'consultation_fee' => 1, // attempted client manipulation must be ignored
        'paid_amount' => 900,
    ])->assertCreated();

    expect($existingAsNew->json('appointment.consultation_fee'))->toBe('900.00')
        ->and($existingAsNew->json('appointment.payment_status'))->toBe('pending')
        ->and($existingAsNew->json('appointment.paid_amount'))->toBe('0.00');

    // Receptionist books review_consultation & procedure -> always 0.00 and not_required
    $review = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => $bookingDate,
        'start_time' => '10:00',
    ])->assertCreated();
    expect($review->json('appointment.consultation_fee'))->toBe('0.00')
        ->and($review->json('appointment.payment_status'))->toBe('not_required');

    $proc = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => $bookingDate,
        'start_time' => '10:30',
    ])->assertCreated();
    expect($proc->json('appointment.consultation_fee'))->toBe('0.00')
        ->and($proc->json('appointment.payment_status'))->toBe('not_required');

    // Confirming public booking preserves fee and pending status without collecting payment
    $this->patchJson("/api/v1/receptionist/appointments/{$pubAppt->id}/confirm")->assertOk();
    expect($pubAppt->fresh()->status)->toBe(AppointmentStatus::Confirmed)
        ->and($pubAppt->fresh()->payment_status)->toBe(AppointmentPaymentStatus::Pending)
        ->and(AppointmentPayment::where('appointment_id', $pubAppt->id)->exists())->toBeFalse();
});

test('receptionist doctors and slots include active doctors hidden from public booking and zero-fee new registration becomes not_required', function () {
    $fx = setupConsultationFixture('0.00', false);
    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    Sanctum::actingAs($fx['receptionist']);

    $this->getJson('/api/v1/receptionist/doctors')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.consultation_fee', '0.00');

    $this->getJson("/api/v1/receptionist/doctors/{$fx['doctor']->id}/slots?date={$bookingDate}")
        ->assertOk()
        ->assertJsonPath('is_date_available', true);

    $zeroReg = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:00',
    ])->assertCreated();

    expect($zeroReg->json('appointment.consultation_fee'))->toBe('0.00')
        ->and($zeroReg->json('appointment.payment_status'))->toBe('not_required');
    expect(AppointmentPayment::count())->toBe(0);
});

test('receptionist booking-stage payment creates atomic transaction, rejects review/procedure payments, and rolls back on failure', function () {
    $fx = setupConsultationFixture('500.00');
    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    Sanctum::actingAs($fx['receptionist']);

    // Booking with Collect Now
    $paidBooking = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:00',
        'collect_payment' => true,
        'payment_method' => PaymentMethod::Upi->value,
        'payment_reference' => 'UTR123456',
        'payment_notes' => 'Paid at desk',
        'idempotency_key' => 'book-key-001',
    ])->assertCreated();

    expect($paidBooking->json('appointment.payment_status'))->toBe('paid')
        ->and($paidBooking->json('appointment.paid_amount'))->toBe('500.00')
        ->and($paidBooking->json('appointment.payments.0.transaction_number'))->toStartWith('CPAY-')
        ->and($paidBooking->json('appointment.payments.0.collection_stage'))->toBe('booking')
        ->and($paidBooking->json('appointment.payments.0.payment_method'))->toBe('upi');

    // Review consultation & Procedure cannot collect payment
    $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:30',
        'collect_payment' => true,
        'payment_method' => PaymentMethod::Cash->value,
    ])->assertStatus(422);

    $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => $bookingDate,
        'start_time' => '10:00',
        'collect_payment' => true,
        'payment_method' => PaymentMethod::Cash->value,
    ])->assertStatus(422);

    // Reusing same idempotency_key on a DIFFERENT slot/appointment rolls back appointment creation cleanly
    $beforeCount = Appointment::count();
    $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '10:30',
        'collect_payment' => true,
        'payment_method' => PaymentMethod::Cash->value,
        'idempotency_key' => 'book-key-001',
    ])->assertStatus(422);

    expect(Appointment::count())->toBe($beforeCount);
    expect(AppointmentPayment::count())->toBe(1);
});

test('check-in enforces pending new_registration payment, handles late confirmation before payment, and blocks duplicate payments', function () {
    $tz = config('app.timezone', 'Asia/Kolkata');
    Carbon::setTestNow(Carbon::create(2026, 12, 21, 10, 0, 0, $tz)); // Monday 10:00 IST

    $fx = setupConsultationFixture('600.00');
    Sanctum::actingAs($fx['receptionist']);

    // 1. On-time pending New Registration (10:30)
    $onTimePending = Appointment::create([
        'reference' => 'KC-CHK-101',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-21',
        'start_time' => '10:30:00',
        'end_time' => '11:00:00',
        'consultation_fee' => '600.00',
        'payment_status' => AppointmentPaymentStatus::Pending,
        'paid_amount' => '0.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);

    // Check-in without payment is blocked (422)
    $this->postJson("/api/v1/receptionist/appointments/{$onTimePending->id}/check-in")
        ->assertStatus(422);
    expect($onTimePending->fresh()->status)->toBe(AppointmentStatus::Confirmed)
        ->and(AppointmentPayment::count())->toBe(0);

    // Check-in with payment succeeds atomically
    $this->postJson("/api/v1/receptionist/appointments/{$onTimePending->id}/check-in", [
        'check_in_remarks' => 'Arrived on time',
        'payment' => [
            'payment_method' => PaymentMethod::Card->value,
            'reference_number' => 'CARD-7788',
            'idempotency_key' => 'chk-key-101',
        ],
    ])->assertOk()
        ->assertJsonPath('status', AppointmentStatus::CheckedIn->value)
        ->assertJsonPath('appointment.payment_status', 'paid')
        ->assertJsonPath('appointment.paid_amount', '600.00')
        ->assertJsonPath('appointment.payments.0.collection_stage', 'check_in');

    // Double check-in / payment retry is rejected and does NOT create another payment
    $this->postJson("/api/v1/receptionist/appointments/{$onTimePending->id}/check-in", [
        'payment' => [
            'payment_method' => PaymentMethod::Cash->value,
            'idempotency_key' => 'chk-key-101',
        ],
    ])->assertStatus(422);
    expect(AppointmentPayment::where('appointment_id', $onTimePending->id)->count())->toBe(1);

    // Direct service duplicate-payment attempt also throws ValidationException
    expect(fn () => app(AppointmentPaymentService::class)->recordConsultationPayment(
        $onTimePending->fresh(),
        $fx['receptionist'],
        AppointmentCollectionStage::CheckIn,
        PaymentMethod::Cash
    ))->toThrow(ValidationException::class);

    // 2. Late pending New Registration (09:00): must confirm late BEFORE collecting payment
    $latePending = Appointment::create([
        'reference' => 'KC-CHK-102',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-21',
        'start_time' => '09:00:00',
        'end_time' => '09:30:00',
        'consultation_fee' => '600.00',
        'payment_status' => AppointmentPaymentStatus::Pending,
        'paid_amount' => '0.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);

    // Calling check-in even with payment but without confirm_late stops at late warning & records NO payment
    $latePrompt = $this->postJson("/api/v1/receptionist/appointments/{$latePending->id}/check-in", [
        'payment' => [
            'payment_method' => PaymentMethod::Cash->value,
            'idempotency_key' => 'chk-key-102',
        ],
    ])->assertOk();
    expect($latePrompt->json('requires_confirmation'))->toBeTrue()
        ->and($latePending->fresh()->status)->toBe(AppointmentStatus::Confirmed)
        ->and($latePending->fresh()->payment_status)->toBe(AppointmentPaymentStatus::Pending)
        ->and(AppointmentPayment::where('appointment_id', $latePending->id)->exists())->toBeFalse();

    // Confirming late + payment succeeds atomically
    $this->postJson("/api/v1/receptionist/appointments/{$latePending->id}/check-in", [
        'confirm_late' => true,
        'check_in_remarks' => 'Traffic delay',
        'payment' => [
            'payment_method' => PaymentMethod::Cash->value,
            'idempotency_key' => 'chk-key-102',
        ],
    ])->assertOk()
        ->assertJsonPath('requires_confirmation', false)
        ->assertJsonPath('check_in_type', 'late')
        ->assertJsonPath('status', AppointmentStatus::CheckedIn->value)
        ->assertJsonPath('appointment.payment_status', 'paid');

    // 3. Already-paid New Registration, zero-fee New Registration, Review Consultation, and Procedure check in without payment
    $alreadyPaid = Appointment::create([
        'reference' => 'KC-CHK-103',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-21',
        'start_time' => '11:00:00',
        'end_time' => '11:30:00',
        'consultation_fee' => '600.00',
        'payment_status' => AppointmentPaymentStatus::Paid,
        'paid_amount' => '600.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);
    $this->postJson("/api/v1/receptionist/appointments/{$alreadyPaid->id}/check-in")
        ->assertOk()
        ->assertJsonPath('status', AppointmentStatus::CheckedIn->value);

    // Passing redundant payment on already-paid appointment is rejected (422)
    $alreadyPaid2 = Appointment::create([
        'reference' => 'KC-CHK-104',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-21',
        'start_time' => '11:30:00',
        'end_time' => '12:00:00',
        'consultation_fee' => '600.00',
        'payment_status' => AppointmentPaymentStatus::Paid,
        'paid_amount' => '600.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);
    $this->postJson("/api/v1/receptionist/appointments/{$alreadyPaid2->id}/check-in", [
        'payment' => ['payment_method' => PaymentMethod::Cash->value],
    ])->assertStatus(422);

    $review = Appointment::create([
        'reference' => 'KC-CHK-105',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::ReviewConsultation,
        'appointment_date' => '2026-12-21',
        'start_time' => '12:00:00',
        'end_time' => '12:30:00',
        'consultation_fee' => '0.00',
        'payment_status' => AppointmentPaymentStatus::NotRequired,
        'paid_amount' => '0.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);
    $this->postJson("/api/v1/receptionist/appointments/{$review->id}/check-in")->assertOk();

    // Failed check-in (e.g. tomorrow's pending appointment) rolls back payment
    $tomorrowPending = Appointment::create([
        'reference' => 'KC-CHK-106',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-22',
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'consultation_fee' => '600.00',
        'payment_status' => AppointmentPaymentStatus::Pending,
        'paid_amount' => '0.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);
    $this->postJson("/api/v1/receptionist/appointments/{$tomorrowPending->id}/check-in", [
        'payment' => ['payment_method' => PaymentMethod::Cash->value],
    ])->assertStatus(422);
    expect($tomorrowPending->fresh()->payment_status)->toBe(AppointmentPaymentStatus::Pending)
        ->and(AppointmentPayment::where('appointment_id', $tomorrowPending->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

test('paid appointment preserves payment after rescheduling and cancellation, and todays collection summary excludes non-eligible and physio payments', function () {
    $tz = config('app.timezone', 'Asia/Kolkata');
    Carbon::setTestNow(Carbon::create(2026, 12, 21, 10, 0, 0, $tz)); // Monday

    $fx = setupConsultationFixture('500.00');
    Sanctum::actingAs($fx['receptionist']);

    // 1. Booking-stage payment (Monday 11:30)
    $res1 = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => '2026-12-21',
        'start_time' => '11:30',
        'collect_payment' => true,
        'payment_method' => PaymentMethod::Upi->value,
        'payment_reference' => 'UPI-001',
    ])->assertCreated();

    $aptId1 = $res1->json('appointment.id');

    // Reschedule paid appointment to Tuesday 11:00 -> keeps payment & snapshot, no duplicate payment
    $this->postJson("/api/v1/receptionist/appointments/{$aptId1}/reschedule", [
        'appointment_date' => '2026-12-22',
        'start_time' => '11:00',
    ])->assertOk();

    $reloaded1 = Appointment::with('payments')->findOrFail($aptId1);
    expect($reloaded1->payment_status)->toBe(AppointmentPaymentStatus::Paid)
        ->and((string) $reloaded1->paid_amount)->toBe('500.00')
        ->and((string) $reloaded1->consultation_fee)->toBe('500.00')
        ->and($reloaded1->payments)->toHaveCount(1);

    // Cancel paid appointment -> keeps payment history intact, no refund
    $this->postJson("/api/v1/receptionist/appointments/{$aptId1}/cancel", [
        'reason' => 'Patient requested cancellation',
    ])->assertOk();

    expect($reloaded1->fresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and($reloaded1->fresh()->payment_status)->toBe(AppointmentPaymentStatus::Paid)
        ->and(AppointmentPayment::where('appointment_id', $aptId1)->count())->toBe(1);

    // 2. Check-in-stage payment today (Cash, 500)
    $apt2 = Appointment::create([
        'reference' => 'KC-SUM-202',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-21',
        'start_time' => '10:30:00',
        'end_time' => '11:00:00',
        'consultation_fee' => '500.00',
        'payment_status' => AppointmentPaymentStatus::Pending,
        'paid_amount' => '0.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);
    $this->postJson("/api/v1/receptionist/appointments/{$apt2->id}/check-in", [
        'payment' => ['payment_method' => PaymentMethod::Cash->value],
    ])->assertOk();

    // 3. Pending New Registration today (must be excluded from collection totals)
    Appointment::create([
        'reference' => 'KC-SUM-203',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-21',
        'start_time' => '14:00:00',
        'end_time' => '14:30:00',
        'consultation_fee' => '500.00',
        'payment_status' => AppointmentPaymentStatus::Pending,
        'paid_amount' => '0.00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);

    // 4. Yesterday's payment in Asia/Kolkata (must be excluded from today's summary)
    $yesterdayApt = Appointment::create([
        'reference' => 'KC-SUM-YEST',
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => '2026-12-20',
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'consultation_fee' => '500.00',
        'payment_status' => AppointmentPaymentStatus::Paid,
        'paid_amount' => '500.00',
        'status' => AppointmentStatus::Completed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);
    AppointmentPayment::create([
        'appointment_id' => $yesterdayApt->id,
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'collected_by' => $fx['receptionist']->id,
        'transaction_number' => 'CPAY-2026-9999',
        'amount' => '500.00',
        'payment_method' => PaymentMethod::Card,
        'collection_stage' => AppointmentCollectionStage::Booking,
        'paid_at' => Carbon::create(2026, 12, 20, 23, 55, 0, $tz),
    ]);

    // 5. Physiotherapy payment today (must be excluded from consultation summary)
    $referral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-9001',
        'patient_id' => $fx['patient']->id,
        'referring_doctor_id' => $fx['doctor']->id,
        'assigned_physio_id' => $fx['physio']->id,
        'referral_date' => '2026-12-21',
        'status' => PhysioReferralStatus::New,
        'treatment_instructions' => 'Physio session',
        'treatment_cost' => '3000.00',
    ]);
    app(PhysioLedgerService::class)->recordPayment($referral, [
        'amount' => 1500,
        'payment_method' => PaymentMethod::Cash->value,
        'payment_date' => '2026-12-21',
    ], $fx['receptionist']);

    // Verify Today's Collection Summary (500 booking UPI [even though cancelled] + 500 check-in Cash = 1000)
    $summaryRes = $this->getJson('/api/v1/receptionist/consultation-collections/today')
        ->assertOk()
        ->assertJsonPath('date', '2026-12-21')
        ->assertJsonPath('timezone', $tz)
        ->assertJsonPath('summary.total_collected', '1000.00')
        ->assertJsonPath('summary.transaction_count', 2)
        ->assertJsonPath('summary.booking_collected', '500.00')
        ->assertJsonPath('summary.check_in_collected', '500.00')
        ->assertJsonCount(2, 'transactions');

    $methods = collect($summaryRes->json('summary.by_payment_method'))->keyBy('payment_method');
    expect($methods['upi']['total'])->toBe('500.00')
        ->and($methods['cash']['total'])->toBe('500.00')
        ->and($methods['card']['total'])->toBe('0.00');

    // Verify appointment payment history endpoint works for receptionist and blocks doctor/physio
    $this->getJson("/api/v1/receptionist/appointments/{$aptId1}/payments")
        ->assertOk()
        ->assertJsonPath('payment_status', 'paid')
        ->assertJsonCount(1, 'payments');

    Sanctum::actingAs($fx['doctorUser']);
    $this->getJson('/api/v1/receptionist/consultation-collections/today')->assertStatus(403);
    $this->getJson("/api/v1/receptionist/appointments/{$aptId1}/payments")->assertStatus(403);

    Sanctum::actingAs($fx['physio']);
    $this->getJson('/api/v1/receptionist/consultation-collections/today')->assertStatus(403);
    $this->getJson('/api/v1/receptionist/consultation-ledger')->assertStatus(403);

    Sanctum::actingAs($fx['admin']);
    $ledgerRes = $this->getJson('/api/v1/receptionist/consultation-ledger')
        ->assertOk()
        ->assertJsonPath('summary.total_collected', 1500)
        ->assertJsonPath('summary.booking_collected', 1000)
        ->assertJsonPath('summary.check_in_collected', 500)
        ->assertJsonPath('summary.transaction_count', 3)
        ->assertJsonCount(3, 'data');

    Sanctum::actingAs($fx['receptionist']);
    $this->getJson('/api/v1/receptionist/consultation-ledger?collection_stage=check_in')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect($ledgerRes->json('data.0.transaction_number'))->toStartWith('CPAY-');

    Carbon::setTestNow();
});
