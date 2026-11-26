<?php

use App\Enums\AppointmentStatus;
use App\Enums\PhysioAppointmentStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PhysioAppointment;
use App\Models\PhysiotherapyReferral;
use App\Models\Specialization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('completes end-to-end physiotherapy appointment scheduling and billing workflow', function () {
    $doctorUser = User::factory()->create(['role' => UserRole::Doctor, 'email' => 'doc@clinic.test']);
    $spec = Specialization::create(['name' => 'Orthopedics', 'slug' => 'orthopedics']);
    $doctor = Doctor::create(['name' => 'Dr. Test', 'email' => 'doc@clinic.test', 'mobile_number' => '9998887776', 'specialization_id' => $spec->id, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $patient = Patient::create(['name' => 'John Doe', 'mobile_number' => '9876543210', 'file_number' => 'FILE-9001']);

    $docAppt = Appointment::create([
        'reference' => 'KC900001',
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => 'new_registration',
        'appointment_date' => today()->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '09:15:00',
        'status' => AppointmentStatus::CheckedIn->value,
        'checked_in_at' => now(),
    ]);

    // 1. Doctor completes consultation & refers to physiotherapy (with assigned_physio_id)
    $this->actingAs($doctorUser)
        ->postJson("/api/v1/doctor/appointments/{$docAppt->id}/complete-consultation", [
            'remarks' => 'Lumbar strain',
            'outcome' => 'referred_to_physio',
            'treatment_instructions' => 'Core strengthening',
            'assigned_physio_id' => $physio->id,
            'treatment_cost' => 5000,
        ])
        ->assertOk();

    $referral = PhysiotherapyReferral::where('appointment_id', $docAppt->id)->firstOrFail();
    expect($referral->referral_number)->not->toBeNull();
    expect($referral->assigned_physio_id)->toBe($physio->id);
    expect($referral->status->value)->toBe('awaiting_billing');
    expect($referral->billingPlan)->toBeNull();

    // Pick next Monday (always a working day, not Sunday)
    $nextMonday = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    // 2. Booking without billing plan is rejected
    $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio-appointments', [
            'referral_id' => $referral->id,
            'appointment_date' => $nextMonday,
            'start_time' => '09:00',
        ])
        ->assertStatus(422);

    // 3. Receptionist assigns physio & configures per-session billing (₹500)
    $this->actingAs($receptionist)
        ->patchJson("/api/v1/receptionist/referrals/{$referral->id}/assign", [
            'assigned_physio_id' => $physio->id,
        ])
        ->assertOk();

    $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/referrals/{$referral->id}/billing-plan", [
            'billing_type' => 'per_session',
            'session_charge' => 500,
        ])
        ->assertOk();

    // 4. Slots follow 30m + 10m buffer = 40m interval (09:00, 09:40, 10:20...)
    $slotsRes = $this->actingAs($receptionist)
        ->getJson("/api/v1/receptionist/physio-appointments/slots?date={$nextMonday}")
        ->assertOk();

    $starts = collect($slotsRes->json('slots'))->pluck('start_time')->all();
    expect($starts[0])->toBe('09:00:00');
    expect($starts[1])->toBe('09:40:00');
    expect($starts)->not->toContain('13:00:00'); // Lunch break excluded

    // 5. Book 09:00-09:30 (reserved until 09:40)
    $bookRes = $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio-appointments', [
            'referral_id' => $referral->id,
            'appointment_date' => $nextMonday,
            'start_time' => '09:00',
        ])
        ->assertCreated();

    $physioApptId = $bookRes->json('appointment.id');
    expect($bookRes->json('appointment.reserved_until'))->toBe('09:40:00');
    expect($referral->sessions()->count())->toBe(0); // Booking does NOT create session

    // 6. Overlapping booking inside buffer (09:30) is rejected
    $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio-appointments', [
            'referral_id' => $referral->id,
            'appointment_date' => $nextMonday,
            'start_time' => '09:30',
        ])
        ->assertStatus(422);

    // 7. Start treatment before check-in is rejected
    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/appointments/{$physioApptId}/start-treatment")
        ->assertStatus(422);

    // 8. Check-in, then start treatment
    $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/physio-appointments/{$physioApptId}/check-in")
        ->assertOk();

    $startRes = $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/appointments/{$physioApptId}/start-treatment")
        ->assertCreated();

    $sessionId = $startRes->json('session.id');
    expect(PhysioAppointment::find($physioApptId)->status)->toBe(PhysioAppointmentStatus::InProgress);

    // 9. Complete treatment -> posts ₹500 charge & marks appointment completed
    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/treatment-sessions/{$sessionId}/complete", [
            'treatment_performed' => 'IFT + Exercises',
        ])
        ->assertOk();

    expect(PhysioAppointment::find($physioApptId)->status)->toBe(PhysioAppointmentStatus::Completed);
    expect($referral->fresh()->total_charges)->toBe(5000.0);

    // 10. Close referral -> subsequent booking is rejected
    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/referrals/{$referral->id}/close")
        ->assertOk();

    $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio-appointments', [
            'referral_id' => $referral->id,
            'appointment_date' => $nextMonday,
            'start_time' => '10:20',
        ])
        ->assertStatus(422);
});
