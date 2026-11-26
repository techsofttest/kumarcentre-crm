<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Appointment;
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

    // Setup working shifts for doctor (Mon-Sat 09:00 - 13:00)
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
        'mobile_number' => '9847112345',
        'file_number' => 'PAT-8001',
    ]);
});

it('allows authenticated receptionist to retrieve appointment queue with tab counts', function () {
    Sanctum::actingAs($this->receptionist);

    Appointment::create([
        'reference' => 'APT-001',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => Carbon::now()->next(Carbon::MONDAY)->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '09:30:00',
        'status' => AppointmentStatus::PendingConfirmation->value,
    ]);

    $response = $this->getJson('/api/v1/receptionist/appointments?tab=pending');

    $response->assertOk()
        ->assertJsonStructure([
            'data',
            'meta' => ['total', 'current_page'],
            'counts' => ['pending', 'confirmed', 'today', 'upcoming', 'cancelled'],
        ])
        ->assertJsonPath('counts.pending', 1);
});

it('allows receptionist to confirm a pending booking', function () {
    Sanctum::actingAs($this->receptionist);

    $appointment = Appointment::create([
        'reference' => 'APT-002',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => Carbon::now()->next(Carbon::TUESDAY)->toDateString(),
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'status' => AppointmentStatus::PendingConfirmation->value,
    ]);

    $response = $this->patchJson("/api/v1/receptionist/appointments/{$appointment->id}/confirm");

    $response->assertOk()
        ->assertJson([
            'status' => 'confirmed',
        ]);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => 'confirmed',
        'confirmed_by' => $this->receptionist->id,
    ]);
});

it('allows receptionist to reject a booking with mandatory reason', function () {
    Sanctum::actingAs($this->receptionist);

    $appointment = Appointment::create([
        'reference' => 'APT-003',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => Carbon::now()->next(Carbon::WEDNESDAY)->toDateString(),
        'start_time' => '11:00:00',
        'end_time' => '11:30:00',
        'status' => AppointmentStatus::PendingConfirmation->value,
    ]);

    $response = $this->patchJson("/api/v1/receptionist/appointments/{$appointment->id}/reject", [
        'reason' => 'Invalid file number provided by patient.',
    ]);

    $response->assertOk()
        ->assertJson([
            'status' => 'rejected',
        ]);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => 'rejected',
        'rejection_reason' => 'Invalid file number provided by patient.',
    ]);
});

it('allows receptionist to assign procedure appointments to a physiotherapist', function () {
    Sanctum::actingAs($this->receptionist);

    $appointment = Appointment::create([
        'reference' => 'APT-004',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => Carbon::now()->next(Carbon::THURSDAY)->toDateString(),
        'start_time' => '09:30:00',
        'end_time' => '10:00:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $response = $this->patchJson("/api/v1/receptionist/appointments/{$appointment->id}/assign-physio", [
        'physio_id' => $this->physiotherapist->id,
    ]);

    $response->assertOk()
        ->assertJsonPath('assigned_physiotherapist.id', $this->physiotherapist->id);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'assigned_physio_id' => $this->physiotherapist->id,
    ]);
});
