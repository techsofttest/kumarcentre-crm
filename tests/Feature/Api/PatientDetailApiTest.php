<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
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

    $this->specialization = Specialization::create([
        'name' => 'Orthopedics & Spine Rehabilitation',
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

    $this->patient = Patient::create([
        'name' => 'Ramesh Kumar',
        'mobile_number' => '9876543210',
        'email' => 'ramesh@example.com',
        'date_of_birth' => '1985-06-15',
        'gender' => 'male',
        'file_number' => 'KC-2026-0001',
    ]);
});

test('patient detail endpoint returns patient data and appointments with doctor specialization correctly', function () {
    Sanctum::actingAs($this->receptionist);

    // Create upcoming appointment
    Appointment::create([
        'reference' => 'KC000001',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration,
        'appointment_date' => Carbon::tomorrow()->toDateString(),
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'status' => AppointmentStatus::Confirmed,
    ]);

    // Create completed appointment with internal notes and doctor consultation remarks
    $completedApt = Appointment::create([
        'reference' => 'KC000002',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation,
        'appointment_date' => Carbon::yesterday()->toDateString(),
        'start_time' => '11:00:00',
        'end_time' => '11:30:00',
        'status' => AppointmentStatus::Completed,
        'internal_notes' => 'Patient has mild lower back pain on movement.',
        'completed_at' => Carbon::yesterday()->setTime(11, 25),
    ]);

    Consultation::create([
        'appointment_id' => $completedApt->id,
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'remarks' => 'Diagnosed with lumbar strain. Prescribed rest and light mobility exercises.',
        'outcome' => 'completed',
        'completed_at' => Carbon::yesterday()->setTime(11, 25),
    ]);

    $response = $this->getJson("/api/v1/patients/{$this->patient->id}");

    $response->assertOk()
        ->assertJsonPath('patient.name', 'Ramesh Kumar')
        ->assertJsonPath('patient.file_number', 'KC-2026-0001')
        ->assertJsonPath('upcoming_appointments.0.reference', 'KC000001')
        ->assertJsonPath('upcoming_appointments.0.doctor_name', 'Dr. Sasikumar')
        ->assertJsonPath('upcoming_appointments.0.doctor_specialization', 'Orthopedics & Spine Rehabilitation')
        ->assertJsonPath('completed_appointments.0.reference', 'KC000002')
        ->assertJsonPath('completed_appointments.0.doctor_name', 'Dr. Sasikumar')
        ->assertJsonPath('completed_appointments.0.doctor_specialization', 'Orthopedics & Spine Rehabilitation')
        ->assertJsonPath('completed_appointments.0.appointment_notes', 'Patient has mild lower back pain on movement.')
        ->assertJsonPath('completed_appointments.0.doctor_remarks', 'Diagnosed with lumbar strain. Prescribed rest and light mobility exercises.');
});

test('patient detail endpoint returns 404 for non-existent patient', function () {
    Sanctum::actingAs($this->receptionist);

    $response = $this->getJson('/api/v1/patients/99999');

    $response->assertNotFound();
});
