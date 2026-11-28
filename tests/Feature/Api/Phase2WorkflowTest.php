<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\ReminderResponse;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentStatusHistory;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('unlinked doctor user receives 403 on doctor appointments endpoint', function () {
    $doctorUser = User::factory()->create(['role' => UserRole::Doctor, 'is_active' => true]);

    $this->actingAs($doctorUser)
        ->getJson('/api/v1/doctor/appointments')
        ->assertStatus(403);
});

test('receptionist checkIn stores null reason instead of user id in status history', function () {
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $spec = Specialization::create(['name' => 'Orthopedics', 'is_active' => true]);
    $doctor = Doctor::create(['name' => 'Dr. Test', 'specialization_id' => $spec->id, 'mobile_number' => '9876500020', 'is_active' => true]);
    $patient = Patient::create([
        'name' => 'CheckIn Patient',
        'mobile_number' => '9876500010',
        'patient_code' => 'PAT-CHK-001',
    ]);

    $appointment = Appointment::create([
        'reference' => 'KC900001',
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => today()->toDateString(),
        'start_time' => now()->addHour()->format('H:i:s'),
        'end_time' => now()->addHour()->addMinutes(20)->format('H:i:s'),
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::NotApplicable,
    ]);

    $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/appointments/{$appointment->id}/check-in")
        ->assertOk();

    $history = AppointmentStatusHistory::where('appointment_id', $appointment->id)->latest('id')->first();
    expect($history)->not->toBeNull();
    expect($history->reason)->toBeNull();
});

test('admin dashboard stats exclude cancelled and rejected appointments and csv export sanitizes formulas', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $spec = Specialization::create(['name' => 'Spine', 'is_active' => true]);
    $doctor = Doctor::create(['name' => 'Dr. Stats', 'specialization_id' => $spec->id, 'mobile_number' => '9876500021', 'is_active' => true]);
    $patient = Patient::create([
        'name' => '=CMD|"/C calc"!A0',
        'mobile_number' => '9876500011',
        'patient_code' => 'PAT-STA-001',
    ]);

    Appointment::create([
        'reference' => 'KC900002',
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => today()->toDateString(),
        'start_time' => '11:00:00',
        'end_time' => '11:20:00',
        'status' => AppointmentStatus::Confirmed,
        'reminder_response' => ReminderResponse::Yes,
    ]);

    Appointment::create([
        'reference' => 'KC900003',
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => today()->toDateString(),
        'start_time' => '11:30:00',
        'end_time' => '11:50:00',
        'status' => AppointmentStatus::Cancelled,
        'reminder_response' => ReminderResponse::No,
    ]);

    $stats = $this->actingAs($admin)->getJson('/api/v1/admin/dashboard-stats')->assertOk();
    expect($stats->json('total_bookings'))->toBe(1);
    expect($stats->json('today_appointments'))->toBe(1);
    expect($stats->json('cancelled_appointments'))->toBe(1);
    expect($stats->json('patient_no_responses'))->toBe(0);

    $csvResponse = $this->actingAs($admin)->get('/api/v1/admin/reports/export?date='.today()->toDateString());
    $csvResponse->assertOk();
    $content = $csvResponse->streamedContent();
    expect($content)->toContain("'=CMD|");
});
