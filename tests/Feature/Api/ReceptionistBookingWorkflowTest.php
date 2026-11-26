<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->receptionist = User::factory()->create([
        'name' => 'Front Desk Receptionist',
        'email' => 'reception@kumarcentres.com',
        'role' => UserRole::Receptionist,
        'is_active' => true,
    ]);

    $this->physiotherapist = User::factory()->create([
        'name' => 'Lead Physiotherapist',
        'email' => 'physio@kumarcentres.com',
        'role' => UserRole::Physiotherapist,
        'is_active' => true,
    ]);

    $this->specialization = Specialization::create([
        'name' => 'Orthopedics & Spine',
        'is_active' => true,
    ]);

    $this->doctor = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $this->specialization->id,
        'mobile_number' => '9840012345',
        'email' => 'dr.sasikumar@kumarcentres.com',
        'default_appointment_duration' => 30,
        'is_active' => true,
        'show_on_public_booking' => true,
    ]);

    // Setup doctor working shift: Monday to Saturday 09:00 - 13:00
    for ($d = 1; $d <= 6; $d++) {
        DoctorSchedule::create([
            'doctor_id' => $this->doctor->id,
            'day_of_week' => $d,
            'is_working' => true,
            'period_start' => '09:00:00',
            'period_end' => '13:00:00',
        ]);
    }

    $this->patient = Patient::create([
        'name' => 'Anjali Nair',
        'mobile_number' => '+919847112345',
        'file_number' => 'FILE-1001',
    ]);
});

it('searches patients by mobile number with partial matching', function () {
    Sanctum::actingAs($this->receptionist);

    $response = $this->getJson('/api/v1/receptionist/patients/search?query=98471&type=mobile');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Anjali Nair')
        ->assertJsonPath('data.0.file_number', 'FILE-1001');
});

it('searches patients by file number with exact and partial matching', function () {
    Sanctum::actingAs($this->receptionist);

    $response = $this->getJson('/api/v1/receptionist/patients/search?query=1001&type=file_number');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Anjali Nair');
});

it('registers a new patient inline with auto-generated file number', function () {
    Sanctum::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/receptionist/patients', [
        'name' => 'Rahul Menon',
        'mobile_number' => '9847223456',
        'alternate_contact_number' => '9847999999',
    ]);

    $response->assertCreated()
        ->assertJsonPath('patient.name', 'Rahul Menon')
        ->assertJsonPath('patient.file_number', 'FILE-1002');

    $this->assertDatabaseHas('patients', [
        'name' => 'Rahul Menon',
        'file_number' => 'FILE-1002',
    ]);
});

it('prevents registering duplicate patient with the same mobile number', function () {
    Sanctum::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/receptionist/patients', [
        'name' => 'Another Anjali',
        'mobile_number' => '+91 98471 12345', // Same mobile as $this->patient
    ]);

    $response->assertStatus(409)
        ->assertJsonPath('is_existing', true)
        ->assertJsonPath('patient.id', $this->patient->id);
});

it('allows registering duplicate patient with the same mobile number when allow_duplicate is true', function () {
    Sanctum::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/receptionist/patients', [
        'name' => 'Another Anjali',
        'mobile_number' => '+91 98471 12345', // Same mobile as $this->patient
        'allow_duplicate' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('patient.name', 'Another Anjali');

    $this->assertDatabaseHas('patients', [
        'name' => 'Another Anjali',
        'mobile_number' => '+91 98471 12345',
    ]);
});

it('creates receptionist appointment with immediate confirmed status and audit fields', function () {
    Sanctum::actingAs($this->receptionist);

    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    $response = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:00',
        'send_whatsapp' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('appointment.status', AppointmentStatus::Confirmed->value)
        ->assertJsonPath('appointment.doctor.name', 'Dr. Sasikumar')
        ->assertJsonPath('appointment.patient.name', 'Anjali Nair');

    $this->assertDatabaseHas('appointments', [
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'status' => AppointmentStatus::Confirmed->value,
        'created_by' => $this->receptionist->id,
        'confirmed_by' => $this->receptionist->id,
    ]);

    // Check WhatsApp notification log created
    $this->assertDatabaseHas('whatsapp_message_logs', [
        'recipient_phone' => $this->patient->mobile_number,
        'status' => 'sent',
    ]);
});

it('prevents double-booking the same doctor slot', function () {
    Sanctum::actingAs($this->receptionist);

    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    // First booking succeeds
    $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:00',
    ])->assertCreated();

    // Second booking on exact same slot fails with 422
    $response = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $bookingDate,
        'start_time' => '09:00',
    ]);

    $response->assertStatus(422)
        ->assertJsonFragment([
            'message' => 'The selected time slot overlaps with an existing appointment for this doctor.',
        ]);
});

it('allows procedure appointment with optional physiotherapist assignment', function () {
    Sanctum::actingAs($this->receptionist);

    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    $response = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => $bookingDate,
        'start_time' => '10:00',
        'assigned_physio_id' => $this->physiotherapist->id,
    ]);

    $response->assertCreated()
        ->assertJsonPath('appointment.assigned_physiotherapist.id', $this->physiotherapist->id)
        ->assertJsonPath('appointment.assigned_physiotherapist.name', 'Lead Physiotherapist');
});

it('rejects review or procedure appointments for patients without a file number', function () {
    Sanctum::actingAs($this->receptionist);

    $noFilePatient = Patient::create([
        'name' => 'Walkin Guest',
        'mobile_number' => '9998887776',
        'file_number' => null,
    ]);

    $bookingDate = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    $response = $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $noFilePatient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => $bookingDate,
        'start_time' => '11:00',
    ]);

    $response->assertStatus(422)
        ->assertJsonFragment([
            'message' => 'Patient must have an existing file number for Review Consultation.',
        ]);
});
