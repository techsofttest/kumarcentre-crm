<?php

use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PhysiotherapyReferral;
use App\Models\PhysioVisit;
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

test('physiotherapist can record payments on assigned referrals but is blocked on unassigned referrals', function () {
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
        ->assertCreated();

    $this->actingAs($physioA)
        ->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $refB->id,
            'amount' => 1000,
            'payment_method' => 'cash',
        ])
        ->assertStatus(403);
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
