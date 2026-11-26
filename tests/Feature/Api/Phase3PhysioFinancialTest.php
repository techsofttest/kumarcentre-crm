<?php

use App\Enums\PhysioReferralStatus;
use App\Enums\PhysioSessionStatus;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PhysioPaymentAllocation;
use App\Models\PhysioSession;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\PhysioLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('refund is idempotent when idempotency_key is reused', function () {
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'Refund Idem Patient',
        'mobile_number' => '9876500030',
        'patient_code' => 'PAT-REF-001',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Standard',
        'treatment_cost' => 5000,
    ]);

    app(PhysioLedgerService::class)->recordPayment($referral, [
        'amount' => 4000,
        'payment_method' => 'cash',
    ], $receptionist);

    $key = 'refund-idem-001';

    $res1 = $this->actingAs($receptionist)->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
        'amount' => 1000,
        'payment_method' => 'cash',
        'reason' => 'Duplicate test',
        'idempotency_key' => $key,
    ])->assertStatus(201);

    $res2 = $this->actingAs($receptionist)->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
        'amount' => 1000,
        'payment_method' => 'cash',
        'reason' => 'Duplicate test',
        'idempotency_key' => $key,
    ])->assertStatus(201);

    expect($res1->json('transaction.id'))->toBe($res2->json('transaction.id'));
    expect((float) $referral->fresh()->total_payments)->toBe(3000.0);
});

test('completeTreatment rejects when an InProgress session exists', function () {
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'Session Guard Patient',
        'mobile_number' => '9876500031',
        'patient_code' => 'PAT-SES-001',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::InProgress,
        'treatment_instructions' => 'Standard',
        'assigned_physio_id' => $physio->id,
        'treatment_cost' => 5000,
    ]);

    PhysioSession::create([
        'referral_id' => $referral->id,
        'patient_id' => $patient->id,
        'physiotherapist_id' => $physio->id,
        'session_number' => 1,
        'session_date' => now()->toDateString(),
        'started_at' => now(),
        'status' => PhysioSessionStatus::InProgress,
    ]);

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/referrals/{$referral->id}/complete-treatment", [
            'remarks' => 'Attempt early complete',
        ])
        ->assertStatus(422);
});

test('reversing a payment on a current referral does not create legacy allocations', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'No Alloc Patient',
        'mobile_number' => '9876500032',
        'patient_code' => 'PAT-NAL-001',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Standard',
        'treatment_cost' => 5000,
    ]);

    $ledger = app(PhysioLedgerService::class);
    $p1 = $ledger->recordPayment($referral, ['amount' => 2000, 'payment_method' => 'cash'], $admin);
    $p2 = $ledger->recordPayment($referral, ['amount' => 1000, 'payment_method' => 'cash'], $admin);

    $ledger->reverseTransaction($p1, 'Mistake', $admin);

    expect(PhysioPaymentAllocation::count())->toBe(0);
    expect((float) $referral->fresh()->total_payments)->toBe(1000.0);
});
