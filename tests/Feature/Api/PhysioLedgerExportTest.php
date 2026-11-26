<?php

use App\Enums\PaymentMethod;
use App\Enums\PhysioLedgerTransactionType;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PhysioLedgerEntry;
use App\Models\PhysiotherapyReferral;
use App\Models\User;
use App\Services\PhysioLedgerExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function createExportTestFixture(): array
{
    $admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Admin User']);
    $patient = Patient::create([
        'name' => 'Export Patient',
        'mobile_number' => '9876543299',
        'patient_code' => 'PAT-EXP-001',
    ]);
    $referral = PhysiotherapyReferral::create([
        'patient_id' => $patient->id,
        'referral_date' => '2026-11-01',
        'status' => PhysioReferralStatus::cases()[0],
        'treatment_instructions' => 'Standard physiotherapy',
        'treatment_cost' => 10000,
    ]);

    return [$admin, $patient, $referral];
}

test('admin and receptionist can export ledger with valid date range', function () {
    [$admin, $patient, $referral] = createExportTestFixture();
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist]);

    PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::PaymentReceived,
        'amount' => 2500,
        'description' => 'Initial payment',
        'transaction_date' => '2026-11-10',
        'reference_number' => 'TXN-2026-9001',
        'payment_method' => PaymentMethod::Cash,
        'created_by' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->get('/api/v1/admin/physio/ledger/export?from_date=2026-11-01&to_date=2026-11-26')
        ->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $this->actingAs($receptionist)
        ->get('/api/v1/receptionist/physio/ledger/export?from_date=2026-11-01&to_date=2026-11-26')
        ->assertOk();
});

test('invalid date range or missing dates are rejected', function () {
    [$admin] = createExportTestFixture();

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/physio/ledger/export')
        ->assertStatus(422);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/physio/ledger/export?from_date=2026-11-20&to_date=2026-11-10')
        ->assertStatus(422);
});

test('unauthorized users cannot export financial data', function () {
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist]);
    $doctor = User::factory()->create(['role' => UserRole::Doctor]);

    $this->actingAs($physio)
        ->getJson('/api/v1/admin/physio/ledger/export?from_date=2026-11-01&to_date=2026-11-26')
        ->assertStatus(403);

    $this->actingAs($doctor)
        ->getJson('/api/v1/receptionist/physio/ledger/export?from_date=2026-11-01&to_date=2026-11-26')
        ->assertStatus(403);
});

test('export data includes boundary dates, excludes out-of-range and historical charge entries, and maps debit/credit accurately', function () {
    [$admin, $patient, $referral] = createExportTestFixture();

    // 1. Boundary start date: PaymentReceived -> Credit 3000
    $payment = PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::PaymentReceived,
        'amount' => 3000,
        'description' => 'Boundary start payment',
        'transaction_date' => '2026-11-01',
        'reference_number' => 'TXN-2026-9010',
        'payment_method' => PaymentMethod::Cash,
        'created_by' => $admin->id,
    ]);

    // 2. Boundary end date: Refund -> Debit 500
    $refund = PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::Refund,
        'amount' => 500,
        'description' => 'Boundary end refund',
        'transaction_date' => '2026-11-26',
        'reference_number' => 'TXN-2026-9011',
        'payment_method' => PaymentMethod::Upi,
        'created_by' => $admin->id,
    ]);

    // 3. Reversal of PaymentReceived -> Debit 3000
    PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::Reversal,
        'amount' => 3000,
        'description' => 'Reversal of payment',
        'transaction_date' => '2026-11-05',
        'reference_number' => 'TXN-2026-9012',
        'reversed_entry_id' => $payment->id,
        'created_by' => $admin->id,
    ]);

    // 4. Reversal of Refund -> Credit 500
    PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::Reversal,
        'amount' => 500,
        'description' => 'Reversal of refund',
        'transaction_date' => '2026-11-26',
        'reference_number' => 'TXN-2026-9013',
        'reversed_entry_id' => $refund->id,
        'created_by' => $admin->id,
    ]);

    // 5. Historical SessionCharge -> must be excluded
    PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::SessionCharge,
        'amount' => 1200,
        'description' => 'Legacy session charge',
        'transaction_date' => '2026-11-10',
        'reference_number' => 'TXN-2026-9014',
        'created_by' => $admin->id,
    ]);

    // 6. Out-of-range PaymentReceived -> must be excluded
    PhysioLedgerEntry::create([
        'patient_id' => $patient->id,
        'referral_id' => $referral->id,
        'transaction_type' => PhysioLedgerTransactionType::PaymentReceived,
        'amount' => 9999,
        'description' => 'Outside range',
        'transaction_date' => '2026-10-31',
        'reference_number' => 'TXN-2026-9015',
        'payment_method' => PaymentMethod::Card,
        'created_by' => $admin->id,
    ]);

    $exportService = app(PhysioLedgerExportService::class);
    $result = $exportService->getExportData('2026-11-01', '2026-11-26');

    expect($result['summary']['total_transactions'])->toBe(4);
    expect($result['summary']['total_credit'])->toBe(3500.0); // 3000 + 500
    expect($result['summary']['total_debit'])->toBe(3500.0);  // 500 + 3000
    expect($result['summary']['net_balance'])->toBe(0.0);    // Original + Reversal offset
});
