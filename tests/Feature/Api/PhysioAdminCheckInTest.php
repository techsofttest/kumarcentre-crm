<?php

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PhysioBillingPlan;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('enforces physiotherapist-only check-in and start-session with assigned physiotherapist and started_by tracking', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $doctor = User::factory()->create(['role' => UserRole::Doctor, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);

    $patient = Patient::create(['name' => 'CheckIn Patient', 'mobile_number' => '9876543222', 'file_number' => 'FILE-9200']);

    $referral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-9200',
        'patient_id' => $patient->id,
        'assigned_physio_id' => $physio->id,
        'treatment_instructions' => 'Shoulder mobility',
        'treatment_cost' => 3000,
        'status' => 'new',
    ]);

    PhysioBillingPlan::create([
        'referral_id' => $referral->id,
        'billing_type' => 'per_session',
        'session_charge' => 500,
    ]);

    // Unauthorized roles cannot check in or start session
    foreach ([$admin, $receptionist, $doctor] as $unauthUser) {
        $this->actingAs($unauthUser)
            ->postJson("/api/v1/physio-admin/referrals/{$referral->id}/check-in")
            ->assertStatus(403);

        $this->actingAs($unauthUser)
            ->postJson("/api/v1/physiotherapist/referrals/{$referral->id}/start-session")
            ->assertStatus(403);
    }

    // Physiotherapist checks in patient
    $checkInRes = $this->actingAs($physio)
        ->postJson("/api/v1/physio-admin/referrals/{$referral->id}/check-in")
        ->assertCreated();

    $visitId = $checkInRes->json('visit.id');

    // Duplicate active check-in is prevented
    $this->actingAs($physio)
        ->postJson("/api/v1/physio-admin/referrals/{$referral->id}/check-in")
        ->assertStatus(422);

    // Physiotherapist starts session -> assigned to $physio, started_by = $physio
    $startRes = $this->actingAs($physio)
        ->postJson("/api/v1/physio-admin/visits/{$visitId}/start-session")
        ->assertCreated();

    expect($startRes->json('session.physiotherapist_id'))->toBe($physio->id);
    expect($startRes->json('session.started_by'))->toBe($physio->id);
});
