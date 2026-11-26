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
use App\Services\AppointmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('can seed admin and create specialization, doctor, schedule, patient and appointment', function () {
    $admin = User::create([
        'name' => 'Admin User',
        'email' => 'admin@example.com',
        'password' => bcrypt('password'),
        'role' => UserRole::Admin,
        'is_active' => true,
    ]);

    $specialization = Specialization::create([
        'name' => 'Orthopedics',
        'description' => 'Bone and spine specialist',
        'is_active' => true,
    ]);

    $doctor = Doctor::create([
        'name' => 'Dr. John Smith',
        'specialization_id' => $specialization->id,
        'mobile_number' => '+1234567890',
        'email' => 'john.smith@example.com',
        'default_appointment_duration' => 30,
        'is_active' => true,
        'show_on_public_booking' => true,
    ]);

    // Monday schedule (day_of_week 1)
    DoctorSchedule::create([
        'doctor_id' => $doctor->id,
        'day_of_week' => 1,
        'is_working' => true,
        'period_start' => '09:00:00',
        'period_end' => '17:00:00',
        'sort_order' => 1,
    ]);

    $patient = Patient::create([
        'name' => 'Jane Doe',
        'mobile_number' => '+1987654321',
        'file_number' => 'PAT-001',
    ]);

    $service = app(AppointmentService::class);

    // Pick next Monday
    $nextMonday = Carbon::now()->next(Carbon::MONDAY)->toDateString();

    $appointment = $service->create([
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $nextMonday,
        'start_time' => '10:00',
        'end_time' => '10:30',
        'internal_notes' => 'First visit for lower back pain',
    ]);

    expect($appointment)->toBeInstanceOf(Appointment::class)
        ->and($appointment->reference)->toStartWith('KC')
        ->and($appointment->status)->toBe(AppointmentStatus::PendingConfirmation);

    // Confirm appointment
    $service->confirm($appointment);
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Confirmed);

    // Complete appointment
    $service->complete($appointment->fresh());
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Completed);
});
