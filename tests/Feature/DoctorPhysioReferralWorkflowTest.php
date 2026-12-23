<?php

use App\Enums\AppointmentStatus;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PhysiotherapyReferral;
use App\Models\Specialization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('creates doctor physio referrals directly as new and allows scheduling and starting sessions without billing plan', function () {
    $doctorUser = User::factory()->create(['role' => UserRole::Doctor, 'email' => 'doc-ref@clinic.test']);
    $spec = Specialization::create(['name' => 'Orthopedics', 'slug' => 'orthopedics']);
    $doctor = Doctor::create([
        'user_id' => $doctorUser->id,
        'name' => 'Dr. Referral',
        'email' => 'doc-ref@clinic.test',
        'mobile_number' => '9998887771',
        'specialization_id' => $spec->id,
        'is_active' => true,
    ]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'Physio Flow Patient',
        'mobile_number' => '9876543299',
        'file_number' => 'FILE-9501',
    ]);

    $appointment = Appointment::create([
        'reference' => 'KC950001',
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => 'new_registration',
        'appointment_date' => today()->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '09:15:00',
        'status' => AppointmentStatus::CheckedIn->value,
        'checked_in_at' => now(),
    ]);

    $this->actingAs($doctorUser)
        ->postJson("/api/v1/doctor/appointments/{$appointment->id}/complete-consultation", [
            'remarks' => 'Lumbar pain',
            'outcome' => 'referred_to_physio',
            'treatment_instructions' => 'Lumbar stabilization',
            'assigned_physio_id' => $physio->id,
            'treatment_cost' => 4500,
        ])
        ->assertOk();

    $referral = PhysiotherapyReferral::where('appointment_id', $appointment->id)->firstOrFail();
    expect($referral->status)->toBe(PhysioReferralStatus::New)
        ->and($referral->billingPlan)->toBeNull()
        ->and((float) $referral->treatment_cost)->toBe(4500.0);

    // Next Monday (always a clinic working day)
    $nextMonday = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    // Booking succeeds with treatment_cost and no billingPlan
    $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio-appointments', [
            'referral_id' => $referral->id,
            'appointment_date' => $nextMonday,
            'start_time' => '09:00',
        ])
        ->assertCreated();

    // Unpriced referral without billingPlan is still rejected
    $unpricedReferral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-9502',
        'patient_id' => $patient->id,
        'assigned_physio_id' => $physio->id,
        'treatment_instructions' => 'Unpriced',
        'treatment_cost' => null,
        'status' => PhysioReferralStatus::New->value,
    ]);

    $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio-appointments', [
            'referral_id' => $unpricedReferral->id,
            'appointment_date' => $nextMonday,
            'start_time' => '10:20',
        ])
        ->assertStatus(422);

    // Dashboard counts and session start work on both new and legacy awaiting_billing referrals
    $legacyReferral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-9503',
        'patient_id' => $patient->id,
        'assigned_physio_id' => $physio->id,
        'treatment_instructions' => 'Legacy awaiting billing',
        'treatment_cost' => 3000,
        'status' => PhysioReferralStatus::AwaitingBilling->value,
    ]);

    $this->actingAs($physio)
        ->getJson('/api/v1/physiotherapist/dashboard')
        ->assertOk()
        ->assertJsonPath('summary.new_referrals', 3);

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/referrals/{$legacyReferral->id}/start-session")
        ->assertCreated();

    expect($legacyReferral->fresh()->status)->toBe(PhysioReferralStatus::InProgress);

    // Physiotherapist dashboard omits financial fields, and physio cannot record payments
    $physioDash = $this->actingAs($physio)->getJson('/api/v1/physiotherapist/dashboard')->assertOk();
    $physioRefRow = collect($physioDash->json('referrals.data'))->firstWhere('id', $referral->id);
    expect($physioRefRow)->not->toHaveKey('payment_status')
        ->and($physioRefRow)->not->toHaveKey('outstanding_balance');

    $this->actingAs($physio)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $referral->id,
            'amount' => 2000,
            'payment_method' => 'cash',
        ])
        ->assertStatus(403);

    // Receptionist dashboard payment_status reflects Unpaid -> Partial -> Paid for treatment_cost referrals without billingPlan
    $dashUnpaid = $this->actingAs($receptionist)->getJson('/api/v1/physiotherapist/dashboard')->assertOk();
    $refRow = collect($dashUnpaid->json('referrals.data'))->firstWhere('id', $referral->id);
    expect($refRow['payment_status'])->toBe('Unpaid');

    $this->actingAs($receptionist)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $referral->id,
            'amount' => 2000,
            'payment_method' => 'cash',
        ])
        ->assertCreated();

    $dashPartial = $this->actingAs($receptionist)->getJson('/api/v1/physiotherapist/dashboard')->assertOk();
    $refRowPartial = collect($dashPartial->json('referrals.data'))->firstWhere('id', $referral->id);
    expect($refRowPartial['payment_status'])->toBe('Partial');

    $this->actingAs($receptionist)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $referral->id,
            'amount' => 2500,
            'payment_method' => 'upi',
        ])
        ->assertCreated();

    $dashPaid = $this->actingAs($receptionist)->getJson('/api/v1/physiotherapist/dashboard')->assertOk();
    $refRowPaid = collect($dashPaid->json('referrals.data'))->firstWhere('id', $referral->id);
    expect($refRowPaid['payment_status'])->toBe('Paid');
});
