<?php

use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\PhysiotherapyReferral;
use App\Models\PhysioVisit;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('physiotherapist only sees their own assigned referrals and visits in queue and cannot check in or start session for another physio', function () {
    $physioA = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $physioB = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'Security Patient',
        'mobile_number' => '9876500001',
        'patient_code' => 'PAT-SEC-001',
    ]);

    $refA = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Physio A',
        'assigned_physio_id' => $physioA->id,
        'treatment_cost' => 5000,
    ]);

    $refB = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Physio B',
        'assigned_physio_id' => $physioB->id,
        'treatment_cost' => 5000,
    ]);

    $visitB = PhysioVisit::create([
        'referral_id' => $refB->id,
        'patient_id' => $patient->id,
        'physiotherapist_id' => $physioB->id,
        'status' => 'checked_in',
        'checked_in_at' => now(),
        'checked_in_by' => $physioB->id,
    ]);

    $queueRes = $this->actingAs($physioA)->getJson('/api/v1/physio-admin/queue')->assertOk();
    $referralIds = collect($queueRes->json('referrals'))->pluck('id')->all();
    expect($referralIds)->toContain($refA->id);
    expect($referralIds)->not->toContain($refB->id);

    $this->actingAs($physioA)
        ->postJson("/api/v1/physio-admin/referrals/{$refB->id}/check-in")
        ->assertStatus(403);

    $this->actingAs($physioA)
        ->postJson("/api/v1/physio-admin/visits/{$visitB->id}/start-session")
        ->assertStatus(403);
});

test('admin and receptionist can access shared receptionist routes while physiotherapist is blocked', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);

    $this->actingAs($admin)->getJson('/api/v1/receptionist/appointments')->assertOk();
    $this->actingAs($receptionist)->getJson('/api/v1/receptionist/appointments')->assertOk();
    $this->actingAs($physio)->getJson('/api/v1/receptionist/appointments')->assertStatus(403);
});

test('physiotherapist is blocked from recording payments on assigned and unassigned referrals while receptionist and admin can', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $physioA = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $physioB = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'Physio Payment Patient',
        'mobile_number' => '9876500002',
        'patient_code' => 'PAT-PAY-001',
    ]);

    $refA = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Physio A Rehab',
        'assigned_physio_id' => $physioA->id,
        'treatment_cost' => 3000,
    ]);

    $refB = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Physio B Rehab',
        'assigned_physio_id' => $physioB->id,
        'treatment_cost' => 3000,
    ]);

    $this->actingAs($physioA)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $refA->id,
            'amount' => 1000,
            'payment_method' => 'cash',
        ])
        ->assertStatus(403);

    $this->actingAs($physioA)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $refB->id,
            'amount' => 1000,
            'payment_method' => 'cash',
        ])
        ->assertStatus(403);

    $this->actingAs($receptionist)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $refA->id,
            'amount' => 1000,
            'payment_method' => 'cash',
        ])
        ->assertCreated();

    $this->actingAs($admin)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $refB->id,
            'amount' => 1000,
            'payment_method' => 'cash',
        ])
        ->assertCreated();
});

test('receptionist can access admin dashboard stats while doctor and physio are blocked and admin-only routes stay restricted', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $doctor = User::factory()->create(['role' => UserRole::Doctor, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);

    $this->actingAs($admin)->getJson('/api/v1/admin/dashboard-stats')->assertOk();
    $this->actingAs($receptionist)->getJson('/api/v1/admin/dashboard-stats')->assertOk();
    $this->actingAs($doctor)->getJson('/api/v1/admin/dashboard-stats')->assertStatus(403);
    $this->actingAs($physio)->getJson('/api/v1/admin/dashboard-stats')->assertStatus(403);
    $this->actingAs($receptionist)->getJson('/api/v1/admin/doctors')->assertStatus(403);
});

test('receptionist and admin can view active doctors with specialization and schedules while doctor and physio are blocked', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $doctorUser = User::factory()->create(['role' => UserRole::Doctor, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);

    $spec = Specialization::create(['name' => 'Orthopedic & Spine Rehabilitation', 'is_active' => true]);
    $activeDoc = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $spec->id,
        'mobile_number' => '+919876543210',
        'default_appointment_duration' => 30,
        'is_active' => true,
        'show_on_public_booking' => false,
    ]);
    DoctorSchedule::create([
        'doctor_id' => $activeDoc->id,
        'day_of_week' => 1,
        'is_working' => true,
        'period_start' => '09:00:00',
        'period_end' => '17:00:00',
        'sort_order' => 1,
    ]);
    Doctor::create([
        'name' => 'Dr. Inactive',
        'specialization_id' => $spec->id,
        'mobile_number' => '+919876543219',
        'default_appointment_duration' => 30,
        'is_active' => false,
        'show_on_public_booking' => true,
    ]);

    $this->actingAs($receptionist)
        ->getJson('/api/v1/receptionist/doctors')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Dr. Sasikumar')
        ->assertJsonPath('data.0.specialization.name', 'Orthopedic & Spine Rehabilitation')
        ->assertJsonCount(1, 'data.0.schedules');

    $this->actingAs($admin)
        ->getJson('/api/v1/receptionist/doctors')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs($doctorUser)->getJson('/api/v1/receptionist/doctors')->assertStatus(403);
    $this->actingAs($physio)->getJson('/api/v1/receptionist/doctors')->assertStatus(403);
});
