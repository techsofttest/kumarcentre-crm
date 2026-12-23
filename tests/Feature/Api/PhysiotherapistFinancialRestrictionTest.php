<?php

use App\Enums\AppointmentCollectionStage;
use App\Enums\AppointmentPaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\PaymentMethod;
use App\Enums\PhysioAppointmentStatus;
use App\Enums\PhysioReferralStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentPayment;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\PhysioAppointment;
use App\Models\PhysioBillingPlan;
use App\Models\PhysioCostRevision;
use App\Models\PhysiotherapyReferral;
use App\Models\PhysioVisit;
use App\Models\Specialization;
use App\Models\User;
use App\Services\PhysioLedgerService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function setupPhysioRestrictionFixture(): array
{
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $doctorUser = User::factory()->create(['role' => UserRole::Doctor, 'is_active' => true]);
    $physio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $otherPhysio = User::factory()->create(['role' => UserRole::Physiotherapist, 'is_active' => true]);
    $contentManager = User::factory()->create(['role' => UserRole::ContentManager, 'is_active' => true]);

    $spec = Specialization::create(['name' => 'Spine Rehabilitation', 'is_active' => true]);
    $doctor = Doctor::create([
        'user_id' => $doctorUser->id,
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $spec->id,
        'mobile_number' => '+919840012345',
        'default_appointment_duration' => 30,
        'consultation_fee' => '750.00',
        'is_active' => true,
        'show_on_public_booking' => true,
    ]);

    for ($day = 1; $day <= 6; $day++) {
        DoctorSchedule::create([
            'doctor_id' => $doctor->id,
            'day_of_week' => $day,
            'is_working' => true,
            'period_start' => '09:00:00',
            'period_end' => '17:00:00',
        ]);
    }

    $patient = Patient::create([
        'name' => 'Anjali Nair',
        'mobile_number' => '+919847112345',
        'file_number' => 'FILE-5001',
    ]);

    $today = Carbon::now('Asia/Kolkata')->toDateString();

    $appointment = Appointment::create([
        'reference' => 'KC-5001',
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $today,
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'status' => AppointmentStatus::Confirmed->value,
        'consultation_fee' => '750.00',
        'payment_status' => AppointmentPaymentStatus::Paid->value,
        'paid_amount' => '750.00',
    ]);

    $consultationPayment = AppointmentPayment::create([
        'appointment_id' => $appointment->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'collected_by' => $receptionist->id,
        'transaction_number' => 'CPAY-2026-5001',
        'amount' => '750.00',
        'payment_method' => PaymentMethod::Cash->value,
        'collection_stage' => AppointmentCollectionStage::Booking->value,
        'idempotency_key' => 'physio-restrict-seed-cpay',
        'paid_at' => now('Asia/Kolkata'),
    ]);

    $assignedReferral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-5001',
        'appointment_id' => $appointment->id,
        'patient_id' => $patient->id,
        'referred_by_doctor_id' => $doctor->id,
        'assigned_physio_id' => $physio->id,
        'referral_date' => $today,
        'status' => PhysioReferralStatus::InProgress->value,
        'treatment_instructions' => 'Lumbar core stabilization',
        'treatment_cost' => '3000.00',
    ]);

    PhysioBillingPlan::create([
        'referral_id' => $assignedReferral->id,
        'billing_type' => 'per_session',
        'session_charge' => '800.00',
    ]);

    PhysioCostRevision::create([
        'referral_id' => $assignedReferral->id,
        'old_cost' => '2500.00',
        'new_cost' => '3000.00',
        'reason' => 'Added electrotherapy',
        'changed_by' => $admin->id,
    ]);

    $unassignedReferral = PhysiotherapyReferral::create([
        'referral_number' => 'PR-2026-5002',
        'patient_id' => $patient->id,
        'referred_by_doctor_id' => $doctor->id,
        'assigned_physio_id' => $otherPhysio->id,
        'referral_date' => $today,
        'status' => PhysioReferralStatus::New->value,
        'treatment_instructions' => 'Cervical traction',
        'treatment_cost' => '2000.00',
    ]);

    PhysioBillingPlan::create([
        'referral_id' => $unassignedReferral->id,
        'billing_type' => 'package',
        'package_name' => 'Neck 5-Pack',
        'package_price' => '2000.00',
        'included_sessions' => 5,
    ]);

    $ledgerService = app(PhysioLedgerService::class);
    $paymentEntry = $ledgerService->recordPayment($assignedReferral, [
        'amount' => 1500,
        'payment_method' => PaymentMethod::Upi->value,
        'payment_reference' => 'UPI5001',
        'notes' => 'Advance collected at desk',
    ], $receptionist);

    $physioAppointment = PhysioAppointment::create([
        'appointment_number' => 'PA-2026-5001',
        'referral_id' => $assignedReferral->id,
        'patient_id' => $patient->id,
        'physiotherapist_id' => $physio->id,
        'created_by' => $receptionist->id,
        'appointment_date' => $today,
        'start_time' => '11:00:00',
        'end_time' => '11:20:00',
        'buffer_minutes' => 10,
        'reserved_until' => '11:30:00',
        'status' => PhysioAppointmentStatus::CheckedIn->value,
        'checked_in_at' => now('Asia/Kolkata'),
    ]);

    return compact(
        'admin',
        'receptionist',
        'doctorUser',
        'physio',
        'otherPhysio',
        'contentManager',
        'doctor',
        'patient',
        'appointment',
        'consultationPayment',
        'assignedReferral',
        'unassignedReferral',
        'paymentEntry',
        'physioAppointment'
    );
}

test('9A. physiotherapist receives 403 on all consultation and physiotherapy payment, billing, ledger, refund, credit, reversal, and export endpoints', function () {
    $fx = setupPhysioRestrictionFixture();
    $physio = $fx['physio'];
    $assignedRef = $fx['assignedReferral'];
    $unassignedRef = $fx['unassignedReferral'];
    $paymentEntry = $fx['paymentEntry'];
    $appointment = $fx['appointment'];

    // Consultation payment & receptionist endpoints -> 403
    $this->actingAs($physio)->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $fx['patient']->id,
        'doctor_id' => $fx['doctor']->id,
        'appointment_type' => 'new_registration',
        'appointment_date' => Carbon::now('Asia/Kolkata')->next(Carbon::MONDAY)->toDateString(),
        'start_time' => '10:30',
        'collect_payment_now' => true,
        'payment_method' => 'cash',
    ])->assertStatus(403);

    $this->actingAs($physio)->postJson("/api/v1/receptionist/appointments/{$appointment->id}/check-in", [
        'payment_method' => 'cash',
    ])->assertStatus(403);

    $this->actingAs($physio)->getJson("/api/v1/receptionist/appointments/{$appointment->id}/payments")
        ->assertStatus(403);

    $this->actingAs($physio)->getJson('/api/v1/receptionist/consultation-collections/today')
        ->assertStatus(403);

    // Admin daily financial reports & exports -> 403
    $this->actingAs($physio)->getJson('/api/v1/admin/reports/daily')->assertStatus(403);
    $this->actingAs($physio)->get('/api/v1/admin/reports/export')->assertStatus(403);

    // Physiotherapy payment, ledger, and billing plan endpoints -> 403 (both assigned and unassigned referrals)
    foreach ([$assignedRef, $unassignedRef] as $referral) {
        $this->actingAs($physio)->postJson('/api/v1/physiotherapist/payments', [
            'referral_id' => $referral->id,
            'amount' => 500,
            'payment_method' => 'cash',
        ])->assertStatus(403);

        $this->actingAs($physio)->postJson("/api/v1/physiotherapist/referrals/{$referral->id}/billing-plan", [
            'billing_type' => 'per_session',
            'session_charge' => 600,
        ])->assertStatus(403);

        $this->actingAs($physio)->postJson("/api/v1/referrals/{$referral->id}/revise-cost", [
            'new_cost' => 3500,
            'reason' => 'Attempted revision',
        ])->assertStatus(403);

        $this->actingAs($physio)->postJson("/api/v1/receptionist/referrals/{$referral->id}/billing-plan", [
            'billing_type' => 'per_session',
            'session_charge' => 600,
        ])->assertStatus(403);

        $this->actingAs($physio)->postJson("/api/v1/receptionist/referrals/{$referral->id}/refund", [
            'amount' => 200,
            'payment_method' => 'cash',
            'reason' => 'Attempted refund',
        ])->assertStatus(403);

        $this->actingAs($physio)->postJson("/api/v1/receptionist/referrals/{$referral->id}/credit", [
            'amount' => 200,
            'reason' => 'Attempted credit',
        ])->assertStatus(403);
    }

    $this->actingAs($physio)->getJson('/api/v1/physiotherapist/ledger')->assertStatus(403);
    $this->actingAs($physio)->postJson('/api/v1/receptionist/physio/payments', [
        'referral_id' => $assignedRef->id,
        'amount' => 500,
        'payment_method' => 'cash',
    ])->assertStatus(403);
    $this->actingAs($physio)->getJson('/api/v1/receptionist/physio/ledger')->assertStatus(403);
    $todayStr = Carbon::now('Asia/Kolkata')->toDateString();
    $this->actingAs($physio)->get("/api/v1/receptionist/physio/ledger/export?from_date={$todayStr}&to_date={$todayStr}")->assertStatus(403);

    $this->actingAs($physio)->postJson("/api/v1/admin/physio/ledger/{$paymentEntry->id}/reverse", [
        'reason' => 'Attempted reversal',
    ])->assertStatus(403);
    $this->actingAs($physio)->getJson('/api/v1/admin/physio/ledger')->assertStatus(403);
    $this->actingAs($physio)->get("/api/v1/admin/physio/ledger/export?from_date={$todayStr}&to_date={$todayStr}")->assertStatus(403);
    $this->actingAs($physio)->getJson('/api/v1/admin/physio/reports')->assertStatus(403);

    // Physiotherapist cannot supply charge_amount when completing a session
    $sessionId = $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/appointments/{$fx['physioAppointment']->id}/start-treatment")
        ->assertCreated()
        ->json('session.id');

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/treatment-sessions/{$sessionId}/complete", [
            'treatment_performed' => 'Mobilization',
            'charge_amount' => 999,
        ])
        ->assertStatus(403);
});

test('9B. physiotherapist API responses exclude all financial and nested billing fields across clinical endpoints', function () {
    $fx = setupPhysioRestrictionFixture();
    $physio = $fx['physio'];
    $assignedRef = $fx['assignedReferral'];

    // Start & complete a session cleanly as physio (check start-treatment and completeTreatmentSession responses)
    $startApptRes = $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/appointments/{$fx['physioAppointment']->id}/start-treatment")
        ->assertCreated();
    $startApptRes->assertJsonMissingPath('session.charge_amount');
    $sessionId = $startApptRes->json('session.id');

    $completeRes = $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/treatment-sessions/{$sessionId}/complete", [
            'treatment_performed' => 'Manual therapy and stretching',
        ])
        ->assertOk();
    $completeRes->assertJsonMissingPath('session.charge_amount');

    // Physio-admin check-in & start-session response excludes charge_amount
    $visit = PhysioVisit::create([
        'referral_id' => $assignedRef->id,
        'patient_id' => $fx['patient']->id,
        'physiotherapist_id' => $physio->id,
        'checked_in_by' => $physio->id,
        'checked_in_at' => now('Asia/Kolkata'),
        'status' => 'checked_in',
    ]);
    $physioAdminStartRes = $this->actingAs($physio)
        ->postJson("/api/v1/physio-admin/visits/{$visit->id}/start-session")
        ->assertCreated();
    $physioAdminStartRes->assertJsonMissingPath('session.charge_amount');

    // 1. Dashboard (including ?filter=outstanding)
    foreach (['/api/v1/physiotherapist/dashboard', '/api/v1/physiotherapist/dashboard?filter=outstanding'] as $url) {
        $dashRes = $this->actingAs($physio)->getJson($url)->assertOk();
        $row = collect($dashRes->json('referrals.data'))->firstWhere('id', $assignedRef->id);
        expect($row)->not->toBeNull();
        foreach ([
            'billing_configured',
            'billing_model',
            'billing_type',
            'session_charge',
            'package_name',
            'package_price',
            'included_sessions',
            'total_charges',
            'total_payments',
            'outstanding_balance',
            'available_advance_credit',
            'payment_status',
        ] as $forbiddenKey) {
            expect($row)->not->toHaveKey($forbiddenKey);
        }
    }

    // 2. Referral detail (including nested treatment_plan and sessions)
    $detailRes = $this->actingAs($physio)
        ->getJson("/api/v1/physiotherapist/referrals/{$assignedRef->id}")
        ->assertOk()
        ->assertJsonMissingPath('billing_plan')
        ->assertJsonMissingPath('financial_summary')
        ->assertJsonMissingPath('cost_revisions')
        ->assertJsonMissingPath('ledger')
        ->assertJsonMissingPath('treatment_plan.billing_type')
        ->assertJsonMissingPath('treatment_plan.package_payment_progress');

    foreach ($detailRes->json('sessions') as $session) {
        expect($session)->not->toHaveKey('charge_amount');
    }

    // 3. Reports
    $reportRes = $this->actingAs($physio)
        ->getJson('/api/v1/physiotherapist/reports')
        ->assertOk()
        ->assertJsonMissingPath('summary.total_collections');
    foreach ($reportRes->json('sessions') as $session) {
        expect($session)->not->toHaveKey('charge_amount');
    }

    // 4. Appointments listing
    $apptRes = $this->actingAs($physio)
        ->getJson('/api/v1/physiotherapist/appointments')
        ->assertOk();
    foreach ($apptRes->json('data') as $item) {
        expect($item)->not->toHaveKey('billing_type');
        if (isset($item['session']) && is_array($item['session'])) {
            expect($item['session'])->not->toHaveKey('charge_amount');
        }
    }

    // 5. Legacy queue
    $queueRes = $this->actingAs($physio)
        ->getJson('/api/v1/physiotherapist/queue')
        ->assertOk();
    foreach ($queueRes->json('data') as $queueAppt) {
        foreach (['consultation_fee', 'payment_status', 'paid_amount'] as $field) {
            expect($queueAppt)->not->toHaveKey($field);
        }
        foreach ($queueAppt['physiotherapy_referrals'] ?? [] as $qRef) {
            expect($qRef)->not->toHaveKey('treatment_cost');
        }
    }

    // 6. Patient details endpoint does not expose payment fields
    $patientRes = $this->actingAs($physio)
        ->getJson("/api/v1/patients/{$fx['patient']->id}")
        ->assertOk();
    foreach ($patientRes->json('upcoming_appointments') as $apt) {
        expect($apt)->not->toHaveKey('consultation_fee')
            ->and($apt)->not->toHaveKey('payment_status')
            ->and($apt)->not->toHaveKey('paid_amount');
    }
});

test('9C. physiotherapist retains all clinical workflows cleanly without financial access', function () {
    $fx = setupPhysioRestrictionFixture();
    $physio = $fx['physio'];
    $assignedRef = $fx['assignedReferral'];

    $this->actingAs($physio)->getJson('/api/v1/physiotherapist/dashboard')->assertOk();
    $this->actingAs($physio)->getJson('/api/v1/physiotherapist/reports')->assertOk();
    $this->actingAs($physio)->getJson('/api/v1/physiotherapist/appointments')->assertOk();
    $this->actingAs($physio)->getJson('/api/v1/physio-admin/queue')->assertOk();
    $this->actingAs($physio)->getJson('/api/v1/patients')->assertOk();
    $this->actingAs($physio)->getJson("/api/v1/patients/{$fx['patient']->id}")->assertOk();
    $this->actingAs($physio)->getJson('/api/v1/clinic-schedule')->assertOk();

    // Check-in visit + start session + complete session
    $visitId = $this->actingAs($physio)
        ->postJson("/api/v1/physio-admin/referrals/{$assignedRef->id}/check-in")
        ->assertCreated()
        ->json('visit.id');

    $sessionId = $this->actingAs($physio)
        ->postJson("/api/v1/physio-admin/visits/{$visitId}/start-session")
        ->assertCreated()
        ->json('session.id');

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/treatment-sessions/{$sessionId}/complete", [
            'treatment_performed' => 'McKenzie lumbar extension therapy',
            'patient_response' => 'Good tolerance',
        ])
        ->assertOk()
        ->assertJsonPath('session.status', 'completed');

    // Start & cancel a session, then complete treatment & close referral
    $session2 = $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/referrals/{$assignedRef->id}/start-session")
        ->assertCreated()
        ->json('session.id');

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/treatment-sessions/{$session2}/cancel", [
            'reason' => 'Patient rescheduled',
        ])
        ->assertOk();

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/referrals/{$assignedRef->id}/complete-treatment", [
            'remarks' => 'Course finished with full mobility recovery',
        ])
        ->assertOk();

    $this->actingAs($physio)
        ->postJson("/api/v1/physiotherapist/referrals/{$assignedRef->id}/close")
        ->assertOk()
        ->assertJsonPath('status', 'closed');
});

test('9D. admin, receptionist, doctor, and content manager retain exact existing access and financial responses', function () {
    $fx = setupPhysioRestrictionFixture();
    $admin = $fx['admin'];
    $receptionist = $fx['receptionist'];
    $doctorUser = $fx['doctorUser'];
    $contentManager = $fx['contentManager'];
    $assignedRef = $fx['assignedReferral'];
    $appointment = $fx['appointment'];

    // Admin & Receptionist retain full financial payloads & payment actions
    foreach ([$admin, $receptionist] as $staff) {
        $dashRes = $this->actingAs($staff)->getJson('/api/v1/physiotherapist/dashboard')->assertOk();
        $row = collect($dashRes->json('referrals.data'))->firstWhere('id', $assignedRef->id);
        expect($row)->toHaveKeys([
            'billing_configured',
            'billing_model',
            'total_charges',
            'total_payments',
            'outstanding_balance',
            'payment_status',
        ]);

        $this->actingAs($staff)
            ->getJson("/api/v1/physiotherapist/referrals/{$assignedRef->id}")
            ->assertOk()
            ->assertJsonStructure([
                'billing_plan',
                'financial_summary' => ['total_charges', 'total_payments', 'outstanding_balance', 'payment_status'],
                'cost_revisions',
                'ledger',
            ]);

        $this->actingAs($staff)
            ->getJson('/api/v1/physiotherapist/reports')
            ->assertOk()
            ->assertJsonStructure(['summary' => ['total_collections']]);

        $apptList = $this->actingAs($staff)
            ->getJson('/api/v1/physiotherapist/appointments')
            ->assertOk()
            ->json('data');
        expect($apptList[0])->toHaveKey('billing_type');

        $this->actingAs($staff)->getJson('/api/v1/physiotherapist/ledger')->assertOk();
        $this->actingAs($staff)->getJson("/api/v1/receptionist/appointments/{$appointment->id}/payments")->assertOk();
        $this->actingAs($staff)->getJson('/api/v1/receptionist/consultation-collections/today')->assertOk();
    }

    // Receptionist can record payment, allocate credit, configure billing plan, and revise cost; admin-only reversal remains 403 for receptionist
    $this->actingAs($receptionist)->postJson('/api/v1/physiotherapist/payments', [
        'referral_id' => $assignedRef->id,
        'amount' => 300,
        'payment_method' => 'cash',
    ])->assertCreated();

    $this->actingAs($receptionist)->postJson("/api/v1/physiotherapist/referrals/{$assignedRef->id}/billing-plan", [
        'billing_type' => 'per_session',
        'session_charge' => 850,
    ])->assertSuccessful();

    $this->actingAs($receptionist)->postJson("/api/v1/admin/physio/ledger/{$fx['paymentEntry']->id}/reverse", [
        'reason' => 'Should stay admin only',
    ])->assertStatus(403);

    $this->actingAs($admin)->postJson("/api/v1/admin/physio/ledger/{$fx['paymentEntry']->id}/reverse", [
        'reason' => 'Admin reversal still permitted',
    ])->assertOk();

    $todayStr = Carbon::now('Asia/Kolkata')->toDateString();
    $this->actingAs($admin)->get("/api/v1/admin/physio/ledger/export?from_date={$todayStr}&to_date={$todayStr}")->assertOk();

    // Doctor retains existing doctor workspace and revise-cost access, and stays blocked on physiotherapist-only routes
    $this->actingAs($doctorUser)->getJson('/api/v1/doctor/queue')->assertOk();
    $this->actingAs($doctorUser)->getJson('/api/v1/doctor/appointments')->assertOk();
    $this->actingAs($doctorUser)->getJson('/api/v1/doctor/profile')->assertOk();
    $this->actingAs($doctorUser)->postJson("/api/v1/referrals/{$assignedRef->id}/revise-cost", [
        'new_cost' => 3200,
        'reason' => 'Doctor cost adjustment',
    ])->assertOk();
    $this->actingAs($doctorUser)->getJson('/api/v1/physiotherapist/dashboard')->assertStatus(403);

    // ContentManager retains Filament access and /auth/me, while remaining blocked on clinical/receptionist APIs
    $this->actingAs($contentManager)->getJson('/api/v1/auth/me')->assertOk();
    expect($contentManager->canAccessPanel(Filament::getDefaultPanel()))->toBeTrue();
    $this->actingAs($contentManager)->getJson('/api/v1/physiotherapist/dashboard')->assertStatus(403);
    $this->actingAs($contentManager)->getJson('/api/v1/receptionist/consultation-collections/today')->assertStatus(403);
});
