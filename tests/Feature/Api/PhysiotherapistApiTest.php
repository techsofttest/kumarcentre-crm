<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->physiotherapist = User::factory()->create([
        'name' => 'Lead Physiotherapist',
        'email' => 'physio@kumarcentres.com',
        'mobile_number' => '9840067890',
        'role' => UserRole::Physiotherapist,
        'is_active' => true,
    ]);

    $this->specialization = Specialization::create([
        'name' => 'Spine & Rehabilitation',
        'is_active' => true,
    ]);

    $this->doctor = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $this->specialization->id,
        'mobile_number' => '9840012345',
        'default_appointment_duration' => 30,
        'is_active' => true,
    ]);

    $this->patient = Patient::create([
        'name' => 'Rahul Menon',
        'mobile_number' => '9847223456',
        'file_number' => 'PAT-8002',
    ]);
});

it('allows physiotherapist to view procedure queue assigned to them', function () {
    Sanctum::actingAs($this->physiotherapist);

    Appointment::create([
        'reference' => 'APT-PHY-01',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'assigned_physio_id' => $this->physiotherapist->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => Carbon::now()->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '09:30:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $response = $this->getJson('/api/v1/physiotherapist/queue');

    $response->assertOk()
        ->assertJsonStructure([
            'data',
            'meta',
            'pending_count',
            'completed_today',
        ])
        ->assertJsonPath('pending_count', 1);
});

it('allows physiotherapist to search assigned patients by mobile number', function () {
    Sanctum::actingAs($this->physiotherapist);

    Appointment::create([
        'reference' => 'APT-PHY-02',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'assigned_physio_id' => $this->physiotherapist->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => Carbon::now()->toDateString(),
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $response = $this->getJson('/api/v1/physiotherapist/queue?search=9847223456');

    $response->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.reference', 'APT-PHY-02');
});

it('allows physiotherapist to mark treatment session as completed with completion notes', function () {
    Sanctum::actingAs($this->physiotherapist);

    $appointment = Appointment::create([
        'reference' => 'APT-PHY-03',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'assigned_physio_id' => $this->physiotherapist->id,
        'appointment_type' => AppointmentType::Procedure->value,
        'appointment_date' => Carbon::now()->toDateString(),
        'start_time' => '11:00:00',
        'end_time' => '11:30:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $response = $this->postJson("/api/v1/physiotherapist/sessions/{$appointment->id}/complete", [
        'completion_notes' => 'Patient completed 45-minute spinal decompression therapy; pain score reduced from 6 to 3.',
    ]);

    $response->assertOk()
        ->assertJson([
            'status' => 'completed',
        ]);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => 'completed',
        'physio_completion_notes' => 'Patient completed 45-minute spinal decompression therapy; pain score reduced from 6 to 3.',
        'completed_by' => $this->physiotherapist->id,
    ]);
});
