<?php

use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PhysioLedgerEntry;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\PhysioLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('payment recording is idempotent when idempotency_key is reused and does not create allocations', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $patient = Patient::create([
        'name' => 'Test Patient',
        'mobile_number' => '9876543210',
        'patient_code' => 'PAT-TEST-001',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Standard physiotherapy',
        'treatment_cost' => 10000,
    ]);

    $key = 'idem-key-12345';

    $response1 = $this->actingAs($admin)->postJson('/api/v1/physiotherapist/payments', [
        'referral_id' => $referral->id,
        'amount' => 4000,
        'payment_method' => 'cash',
        'idempotency_key' => $key,
    ]);
    $response1->assertStatus(201);

    $response2 = $this->actingAs($admin)->postJson('/api/v1/physiotherapist/payments', [
        'referral_id' => $referral->id,
        'amount' => 4000,
        'payment_method' => 'cash',
        'idempotency_key' => $key,
    ]);
    $response2->assertStatus(201);

    expect(PhysioLedgerEntry::where('referral_id', $referral->id)->count())->toBe(1);
    expect($response1->json('transaction.id'))->toBe($response2->json('transaction.id'));

    $referral->refresh();
    expect((float) $referral->total_payments)->toBe(4000.0);
    expect((float) $referral->outstanding_balance)->toBe(6000.0);
    expect((float) $referral->excess_payment)->toBe(0.0);
});

test('refund is allowed up to net collections and rejected above net collections', function () {
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist]);
    $patient = Patient::create([
        'name' => 'Test Patient 2',
        'mobile_number' => '9876543211',
        'patient_code' => 'PAT-TEST-002',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Standard physiotherapy',
        'treatment_cost' => 10000,
    ]);

    $this->actingAs($receptionist)->postJson('/api/v1/physiotherapist/payments', [
        'referral_id' => $referral->id,
        'amount' => 6000,
        'payment_method' => 'upi',
    ])->assertStatus(201);

    // Refund exceeding net collections (6000) should fail
    $this->actingAs($receptionist)->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
        'amount' => 7000,
        'payment_method' => 'upi',
        'reason' => 'Over refund attempt',
    ])->assertStatus(422);

    // Refund within net collections should succeed
    $this->actingAs($receptionist)->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
        'amount' => 2500,
        'payment_method' => 'upi',
        'reason' => 'Partial refund',
    ])->assertStatus(201);

    $referral->refresh();
    expect((float) $referral->total_payments)->toBe(3500.0);
    expect((float) $referral->outstanding_balance)->toBe(6500.0);
});

test('reversing a payment restores net collections and outstanding balance', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $patient = Patient::create([
        'name' => 'Test Patient 3',
        'mobile_number' => '9876543212',
        'patient_code' => 'PAT-TEST-003',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => now()->toDateString(),
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Standard physiotherapy',
        'treatment_cost' => 5000,
    ]);

    $ledgerService = app(PhysioLedgerService::class);
    $payment = $ledgerService->recordPayment($referral, [
        'amount' => 3000,
        'payment_method' => 'card',
    ], $admin);

    $referral->refresh();
    expect((float) $referral->total_payments)->toBe(3000.0);
    expect((float) $referral->outstanding_balance)->toBe(2000.0);

    $reversal = $ledgerService->reverseTransaction($payment, 'Wrong entry', $admin);
    expect($reversal->transaction_type)->toBe(PhysioLedgerTransactionType::Reversal);

    $referral->refresh();
    expect((float) $referral->total_payments)->toBe(0.0);
    expect((float) $referral->outstanding_balance)->toBe(5000.0);
});
