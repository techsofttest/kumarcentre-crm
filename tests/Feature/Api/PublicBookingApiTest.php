<?php

use App\Enums\AppointmentType;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Specialization;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->specialization = Specialization::create([
        'name' => 'Spine & Rehabilitation',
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

    // Schedule: Monday to Saturday from 09:00 to 13:00
    for ($day = 1; $day <= 6; $day++) {
        DoctorSchedule::create([
            'doctor_id' => $this->doctor->id,
            'day_of_week' => $day,
            'is_working' => true,
            'period_start' => '09:00:00',
            'period_end' => '13:00:00',
        ]);
    }
});

it('lists active doctors available for public online booking', function () {
    $response = $this->getJson('/api/v1/public/doctors');

    $response->assertOk()
        ->assertJsonFragment([
            'name' => 'Dr. Sasikumar',
            'specialization' => 'Spine & Rehabilitation',
        ]);
});

it('calculates available time slots for a doctor on a scheduled date', function () {
    // Pick the next Monday
    $date = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    $response = $this->getJson("/api/v1/public/doctors/{$this->doctor->id}/slots?date={$date}");

    $response->assertOk()
        ->assertJsonStructure([
            'date',
            'doctor_id',
            'slots' => [
                '*' => ['start_time', 'start_time_24', 'end_time', 'end_time_24', 'is_available'],
            ],
        ]);
});

it('validates patient file number lookup correctly', function () {
    $patient = Patient::create([
        'name' => 'Anjali Nair',
        'mobile_number' => '9847112345',
        'file_number' => 'FILE-8001',
    ]);

    $validResponse = $this->postJson('/api/v1/public/verify-file-number', [
        'file_number' => 'FILE-8001',
    ]);

    $validResponse->assertOk()
        ->assertJson([
            'valid' => true,
            'patient' => [
                'name' => 'Anjali Nair',
                'file_number' => 'FILE-8001',
            ],
        ]);

    $invalidResponse = $this->postJson('/api/v1/public/verify-file-number', [
        'file_number' => 'NON-EXISTENT',
    ]);

    $invalidResponse->assertNotFound()
        ->assertJson(['valid' => false]);
});

it('submits a new patient registration booking and generates pending confirmation', function () {
    $date = Carbon::now()->next(Carbon::TUESDAY)->toDateString();

    $response = $this->postJson('/api/v1/public/bookings', [
        'name' => 'Rahul Menon',
        'mobile_number' => '9847223456',
        'alternate_contact_number' => '9847299999',
        'email' => 'rahul@example.com',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '09:00:00',
        'notes' => 'Severe lumbar pain',
    ]);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'message',
            'reference',
            'status',
            'appointment' => ['reference', 'doctor', 'date', 'type', 'patient_name'],
        ])
        ->assertJson([
            'status' => 'pending_confirmation',
        ]);

    $this->assertDatabaseHas('appointments', [
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'status' => 'pending_confirmation',
    ]);
});
