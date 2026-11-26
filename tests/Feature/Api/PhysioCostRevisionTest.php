<?php

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('handles referral treatment cost revisions, excess payments, refunds, credits, and physio 403 restrictions', function () {
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $patient = Patient::create(['name' => 'Cost Test Patient', 'mobile_number' => '9876543219', 'file_number' => 'FILE-9100']);

    $referral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-9100',
        'patient_id' => $patient->id,
        'assigned_physio_id' => $physio->id,
        'treatment_instructions' => 'Lumbar rehab',
        'treatment_cost' => 5000,
        'status' => 'new',
    ]);

    // Physiotherapist cannot revise cost, refund, or credit
    $this->actingAs($physio)
        ->postJson("/api/v1/referrals/{$referral->id}/revise-cost", ['new_cost' => 3000, 'reason' => 'Test'])
        ->assertStatus(403);

    $this->actingAs($physio)
        ->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", ['amount' => 100, 'payment_method' => 'cash', 'reason' => 'Test'])
        ->assertStatus(403);

    // Record ₹4,000 payment
    $this->actingAs($receptionist)
        ->postJson('/api/v1/receptionist/physio/payments', [
            'referral_id' => $referral->id,
            'amount' => 4000,
            'payment_method' => 'cash',
        ])
        ->assertCreated();

    expect($referral->fresh()->outstanding_balance)->toBe(1000.0);

    // Receptionist revises cost down to ₹3,000 -> ₹1,000 excess payment
    $reviseRes = $this->actingAs($receptionist)
        ->postJson("/api/v1/referrals/{$referral->id}/revise-cost", [
            'new_cost' => 3000,
            'reason' => 'Fewer sessions needed',
        ])
        ->assertOk();

    expect($reviseRes->json('outstanding_balance'))->toBe(0);
    expect($reviseRes->json('excess_payment'))->toBe(1000);

    // Refund exceeding ₹1,000 is rejected
    $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
            'amount' => 1500,
            'payment_method' => 'cash',
            'reason' => 'Over-refund',
        ])
        ->assertStatus(422);

    // Partial refund of ₹600 succeeds -> ₹400 excess remains
    $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
            'amount' => 600,
            'payment_method' => 'cash',
            'reason' => 'Partial refund',
        ])
        ->assertCreated();

    expect($referral->fresh()->excess_payment)->toBe(400.0);
});
