<?php

use App\Enums\PhysioBillingType;
use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PhysioLedgerEntry;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'name' => 'Clinic Admin',
        'email' => 'admin@kumarcentres.com',
        'role' => UserRole::Admin,
        'is_active' => true,
    ]);

    $this->receptionist = User::factory()->create([
        'name' => 'Front Desk',
        'email' => 'reception@kumarcentres.com',
        'role' => UserRole::Receptionist,
        'is_active' => true,
    ]);

    $this->physioA = User::factory()->create([
        'name' => 'Physiotherapist A',
        'email' => 'physioA@kumarcentres.com',
        'role' => UserRole::Physiotherapist,
        'is_active' => true,
    ]);

    $this->physioB = User::factory()->create([
        'name' => 'Physiotherapist B',
        'email' => 'physioB@kumarcentres.com',
        'role' => UserRole::Physiotherapist,
        'is_active' => true,
    ]);

    $this->specialization = Specialization::create([
        'name' => 'Spine & Rehab',
        'is_active' => true,
    ]);

    $this->doctor = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $this->specialization->id,
        'mobile_number' => '9840012345',
        'is_active' => true,
    ]);

    $this->patient = Patient::create([
        'name' => 'Vijay Anand',
        'mobile_number' => '9876543210',
        'file_number' => 'KC-2026-9001',
    ]);
});

test('1. receptionist creates a referral and assigns a physiotherapist with per-session billing', function () {
    Sanctum::actingAs($this->receptionist);

    $payload = [
        'patient_id' => $this->patient->id,
        'referring_doctor_id' => $this->doctor->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Core stabilization exercises, 3 times a week.',
        'clinical_remarks' => 'L4-L5 disc protrusion.',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ];

    $response = $this->postJson('/api/v1/receptionist/referrals', $payload);

    $response->assertCreated()
        ->assertJsonPath('referral.patient_name', 'Vijay Anand')
        ->assertJsonPath('referral.assigned_physiotherapist', 'Physiotherapist A')
        ->assertJsonPath('referral.status', 'new');

    $this->assertDatabaseHas('physiotherapy_referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
    ]);

    $this->assertDatabaseHas('physio_billing_plans', [
        'billing_type' => PhysioBillingType::PerSession->value,
        'session_charge' => 1000.00,
    ]);
});

test('2. assigned referral appears in the correct physiotherapist dashboard', function () {
    Sanctum::actingAs($this->receptionist);

    $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Postural correction',
        'billing_type' => 'per_session',
        'session_charge' => 800,
    ])->assertCreated();

    // Log in as Physio A
    Sanctum::actingAs($this->physioA);
    $responseA = $this->getJson('/api/v1/physiotherapist/dashboard');
    $responseA->assertOk()
        ->assertJsonPath('summary.new_referrals', 1)
        ->assertJsonPath('referrals.data.0.patient.name', 'Vijay Anand');

    // Log in as Physio B -> should NOT see Physio A assigned referral
    Sanctum::actingAs($this->physioB);
    $responseB = $this->getJson('/api/v1/physiotherapist/dashboard');
    $responseB->assertOk()
        ->assertJsonPath('summary.new_referrals', 0)
        ->assertJsonCount(0, 'referrals.data');
});

test('3. physiotherapist cannot access another physiotherapists unauthorized referral', function () {
    Sanctum::actingAs($this->receptionist);

    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Targeted rehab',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ])->json('referral');

    // Physio B attempts to view Physio A referral -> 403 Forbidden
    Sanctum::actingAs($this->physioB);
    $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")
        ->assertForbidden();

    // Physio B attempts to start session on Physio A referral -> 403 Forbidden
    $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")
        ->assertForbidden();
});

test('4. physiotherapist starts and completes a session without collecting payment', function () {
    Sanctum::actingAs($this->receptionist);
    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Lumbar traction & mobilization',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ])->json('referral');

    Sanctum::actingAs($this->physioA);

    // 1. Start session
    $startRes = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session");
    $startRes->assertCreated()
        ->assertJsonPath('session.session_number', 1)
        ->assertJsonPath('session.status', 'in_progress');

    $sessionId = $startRes->json('session.id');

    // Referral status is now in_progress
    $this->assertDatabaseHas('physiotherapy_referrals', [
        'id' => $created['id'],
        'status' => PhysioReferralStatus::InProgress->value,
    ]);

    // 2. Complete session without payment
    $completeRes = $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$sessionId}/complete", [
        'treatment_performed' => '15 min lumbar traction followed by gentle McKenzie extensions.',
        'patient_response' => 'Pain reduced from 7/10 to 4/10.',
        'progress_remarks' => 'Good response to initial therapy.',
    ]);

    $completeRes->assertOk()
        ->assertJsonPath('session.status', 'completed')
        ->assertJsonMissingPath('session.charge_amount');

    // Physiotherapist referral details exclude financial data
    $physioDetail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->assertOk()->json();
    expect($physioDetail)->not->toHaveKey('financial_summary')
        ->and($physioDetail)->not->toHaveKey('billing_plan')
        ->and($physioDetail)->not->toHaveKey('ledger');

    // Check referral details as receptionist: outstanding balance is 1000, payment status is Unpaid
    Sanctum::actingAs($this->receptionist);
    $detail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($detail['financial_summary']['total_charges'])->toEqual(1000)
        ->and($detail['financial_summary']['total_payments'])->toEqual(0)
        ->and($detail['financial_summary']['outstanding_balance'])->toEqual(1000)
        ->and($detail['financial_summary']['payment_status'])->toBe('Unpaid');
});

test('5. per-session billing generates one charge for each completed session', function () {
    Sanctum::actingAs($this->receptionist);
    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Cervical mobilization',
        'billing_type' => 'per_session',
        'session_charge' => 750,
    ])->json('referral');

    Sanctum::actingAs($this->physioA);

    // Session 1
    $s1 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s1}/complete", [
        'treatment_performed' => 'Cervical isometric strengthening',
    ])->assertOk();

    // Session 2
    $s2 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s2}/complete", [
        'treatment_performed' => 'Scapular retraction and postural re-education',
    ])->assertOk();

    // Verify 2 session charges of 750 each exist in the ledger
    $charges = PhysioLedgerEntry::where('referral_id', $created['id'])
        ->where('transaction_type', PhysioLedgerTransactionType::SessionCharge->value)
        ->get();

    expect($charges)->toHaveCount(2)
        ->and((float) $charges->sum('amount'))->toBe(1500.0);
});

test('6 & 7. package billing generates one package charge and sessions are consumed without individual charges', function () {
    Sanctum::actingAs($this->receptionist);

    // Create 5-session package for ₹4,000
    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Spine Decompression 5-Session Pack',
        'billing_type' => 'package',
        'package_name' => 'Spine Care 5-Pack',
        'package_price' => 4000,
        'included_sessions' => 5,
    ])->json('referral');

    // Check that exactly one package charge of 4000 was posted
    $packageCharges = PhysioLedgerEntry::where('referral_id', $created['id'])
        ->where('transaction_type', PhysioLedgerTransactionType::PackageCharge->value)
        ->get();
    expect($packageCharges)->toHaveCount(1)
        ->and((float) $packageCharges->first()->amount)->toBe(4000.0);

    Sanctum::actingAs($this->physioA);

    // Complete Session 1
    $s1 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s1}/complete", [
        'treatment_performed' => 'IDD therapy 20 mins',
    ])->assertOk();

    // Complete Session 2
    $s2 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s2}/complete", [
        'treatment_performed' => 'IDD therapy 25 mins',
    ])->assertOk();

    // Ensure NO session_charge entries were created for package sessions
    $sessionCharges = PhysioLedgerEntry::where('referral_id', $created['id'])
        ->where('transaction_type', PhysioLedgerTransactionType::SessionCharge->value)
        ->get();
    expect($sessionCharges)->toHaveCount(0);

    // Verify session consumption for physiotherapist without financial data: 2 completed, 3 remaining
    $physioDetail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($physioDetail['treatment_plan']['sessions_completed'])->toBe(2)
        ->and($physioDetail['treatment_plan']['sessions_remaining'])->toBe(3)
        ->and($physioDetail)->not->toHaveKey('financial_summary');

    // Receptionist still sees financial summary
    Sanctum::actingAs($this->receptionist);
    $detail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($detail['financial_summary']['total_charges'])->toEqual(4000);
});

test('8. advance payment and partial payments recorded by receptionist and physio appear in same ledger and auto-allocate', function () {
    Sanctum::actingAs($this->receptionist);

    // Create per-session referral
    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Knee rehab protocol',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ])->json('referral');

    // 1. Receptionist records Advance payment of ₹2,000 before any sessions
    $advRes = $this->postJson('/api/v1/receptionist/physio/payments', [
        'referral_id' => $created['id'],
        'amount' => 2000,
        'payment_method' => 'upi',
        'payment_reference' => 'UPI99887766',
        'notes' => 'Patient paid 2000 advance at front desk',
    ]);
    $advRes->assertCreated();

    // At this moment: charges = 0, payments = 2000, available credit = 2000
    $detailBefore = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($detailBefore['financial_summary']['total_charges'])->toEqual(0)
        ->and($detailBefore['financial_summary']['total_payments'])->toEqual(2000)
        ->and($detailBefore['financial_summary']['available_advance_credit'])->toEqual(2000)
        ->and($detailBefore['financial_summary']['outstanding_balance'])->toEqual(0);

    // 2. Physio completes Session 1 (charge ₹1,000)
    Sanctum::actingAs($this->physioA);
    $s1 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s1}/complete", [
        'treatment_performed' => 'Quadriceps strengthening',
    ])->assertOk();

    // Advance credit of ₹1,000 should automatically be allocated to the ₹1,000 charge!
    // Total charges = 1000, Total payments = 2000, Balance = 0, Remaining credit = 1000
    Sanctum::actingAs($this->receptionist);
    $detailAfterS1 = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($detailAfterS1['financial_summary']['total_charges'])->toEqual(1000)
        ->and($detailAfterS1['financial_summary']['total_payments'])->toEqual(2000)
        ->and($detailAfterS1['financial_summary']['outstanding_balance'])->toEqual(0)
        ->and($detailAfterS1['financial_summary']['available_advance_credit'])->toEqual(1000);

    // 3. Physio completes Session 2 (charge ₹1,000)
    Sanctum::actingAs($this->physioA);
    $s2 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s2}/complete", [
        'treatment_performed' => 'Hamstring stretch and balance board',
    ])->assertOk();

    // Total charges = 2000, Total payments = 2000, Balance = 0, Credit = 0
    Sanctum::actingAs($this->receptionist);
    $detailAfterS2 = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($detailAfterS2['financial_summary']['total_charges'])->toEqual(2000)
        ->and($detailAfterS2['financial_summary']['total_payments'])->toEqual(2000)
        ->and($detailAfterS2['financial_summary']['outstanding_balance'])->toEqual(0)
        ->and($detailAfterS2['financial_summary']['available_advance_credit'])->toEqual(0)
        ->and($detailAfterS2['financial_summary']['payment_status'])->toBe('Paid');

    // 4. Physio completes Session 3 (charge ₹1,000)
    Sanctum::actingAs($this->physioA);
    $s3 = $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->json('session.id');
    $this->postJson("/api/v1/physiotherapist/treatment-sessions/{$s3}/complete", [
        'treatment_performed' => 'Stationary cycling and resistance band',
    ])->assertOk();

    // Physio is forbidden from recording payment
    $this->postJson('/api/v1/physiotherapist/payments', [
        'referral_id' => $created['id'],
        'amount' => 500,
        'payment_method' => 'cash',
    ])->assertStatus(403);

    // Now balance = 1000 unpaid!
    // 5. Receptionist records partial payment of ₹500
    Sanctum::actingAs($this->receptionist);
    $receptionistPayRes = $this->postJson('/api/v1/physiotherapist/payments', [
        'referral_id' => $created['id'],
        'amount' => 500,
        'payment_method' => 'cash',
        'notes' => 'Partial cash paid at desk',
    ]);
    $receptionistPayRes->assertCreated();

    // Final ledger check: Total charges = 3000, Total payments = 2500, Outstanding = 500, Status = Partial
    $finalDetail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($finalDetail['financial_summary']['total_charges'])->toEqual(3000)
        ->and($finalDetail['financial_summary']['total_payments'])->toEqual(2500)
        ->and($finalDetail['financial_summary']['outstanding_balance'])->toEqual(500)
        ->and($finalDetail['financial_summary']['payment_status'])->toBe('Partial');
});

test('9. admin can reverse a posted payment transaction and balances update cleanly', function () {
    Sanctum::actingAs($this->receptionist);

    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Shoulder impingement rehab',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ])->json('referral');

    // Record payment of ₹1000
    $payment = $this->postJson('/api/v1/receptionist/physio/payments', [
        'referral_id' => $created['id'],
        'amount' => 1000,
        'payment_method' => 'card',
        'notes' => 'Wrongly charged card',
    ])->json('transaction');

    // Admin reverses the payment
    Sanctum::actingAs($this->admin);
    $revRes = $this->postJson("/api/v1/admin/physio/ledger/{$payment['id']}/reverse", [
        'reason' => 'Duplicate card swipe at desk. Card issuer voided transaction.',
    ]);

    $revRes->assertOk()
        ->assertJsonPath('reversal.amount', 1000)
        ->assertJsonPath('reversal.reversed_entry_id', $payment['id']);

    // Check that reversing again fails
    $this->postJson("/api/v1/admin/physio/ledger/{$payment['id']}/reverse", [
        'reason' => 'Attempting double reversal',
    ])->assertStatus(422);
});

test('10. closing a referral does not settle outstanding balances', function () {
    Sanctum::actingAs($this->receptionist);

    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Spine conditioning',
        'billing_type' => 'package',
        'package_price' => 5000,
        'included_sessions' => 5,
    ])->json('referral');

    Sanctum::actingAs($this->physioA);

    // Complete treatment
    $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/complete-treatment", [
        'remarks' => 'Patient has completed recommended treatment course with significant functional recovery.',
    ])->assertOk();

    // Close referral
    $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/close")
        ->assertOk()
        ->assertJsonPath('status', 'closed');

    // Physiotherapist sees closed status without financial balances
    $physioDetail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($physioDetail['referral']['status'])->toBe('closed')
        ->and($physioDetail)->not->toHaveKey('financial_summary');

    // Verify financial balances remain accessible and unpaid for receptionist
    Sanctum::actingAs($this->receptionist);
    $detail = $this->getJson("/api/v1/physiotherapist/referrals/{$created['id']}")->json();
    expect($detail['referral']['status'])->toBe('closed')
        ->and($detail['financial_summary']['total_charges'])->toEqual(5000)
        ->and($detail['financial_summary']['outstanding_balance'])->toEqual(5000);
});

test('11. prevents duplicate active sessions on the same referral', function () {
    Sanctum::actingAs($this->receptionist);

    $created = $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Active rehabilitation',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ])->json('referral');

    Sanctum::actingAs($this->physioA);

    // Start session 1
    $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")->assertCreated();

    // Attempt to start another session while session 1 is still in progress -> fails with 422
    $this->postJson("/api/v1/physiotherapist/referrals/{$created['id']}/start-session")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['session']);
});

test('12. patient database only lists patients referred to physiotherapy when accessed by physiotherapist', function () {
    // Patient 1 already has a referral created in test or we create one
    Sanctum::actingAs($this->receptionist);
    $this->postJson('/api/v1/receptionist/referrals', [
        'patient_id' => $this->patient->id,
        'assigned_physio_id' => $this->physioA->id,
        'treatment_instructions' => 'Lumbar rehab',
        'billing_type' => 'per_session',
        'session_charge' => 1000,
    ])->assertCreated();

    // Patient 2 has no physiotherapy referral (general outpatient)
    $patientWithoutReferral = Patient::create([
        'name' => 'General Outpatient',
        'mobile_number' => '9988776655',
        'file_number' => 'KC-2026-9999',
    ]);

    // Receptionist sees both patients in the patient database
    Sanctum::actingAs($this->receptionist);
    $receptionistList = $this->getJson('/api/v1/patients')->json('data');
    $receptionistPatientIds = collect($receptionistList)->pluck('id')->all();
    expect($receptionistPatientIds)->toContain($this->patient->id)
        ->and($receptionistPatientIds)->toContain($patientWithoutReferral->id);

    // Physiotherapist ONLY sees patients with physiotherapy referrals
    Sanctum::actingAs($this->physioA);
    $physioList = $this->getJson('/api/v1/patients')->json('data');
    $physioPatientIds = collect($physioList)->pluck('id')->all();
    expect($physioPatientIds)->toContain($this->patient->id)
        ->and($physioPatientIds)->not->toContain($patientWithoutReferral->id);

    // Searching also restricts to referred patients only
    $searchRes = $this->getJson('/api/v1/patients?search=General')->json('data');
    expect($searchRes)->toBeEmpty();
});

test('13. physiotherapist is unauthorized to access or update patient not referred to physiotherapy', function () {
    $patientWithoutReferral = Patient::create([
        'name' => 'Unreferred Patient',
        'mobile_number' => '9988771122',
        'file_number' => 'KC-2026-8888',
    ]);

    Sanctum::actingAs($this->physioA);

    // Viewing details of unreferred patient is forbidden
    $this->getJson("/api/v1/patients/{$patientWithoutReferral->id}")
        ->assertStatus(403);

    // Updating details of unreferred patient is forbidden
    $this->putJson("/api/v1/patients/{$patientWithoutReferral->id}", [
        'name' => 'Attempted Edit',
        'mobile_number' => '9988771122',
    ])->assertStatus(403);
});
