<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PhysiotherapyReferral;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->specialization = Specialization::create([
        'name' => 'Spine & Orthopaedics',
        'is_active' => true,
    ]);

    $this->doctorUser = User::factory()->create([
        'name' => 'Dr. Sasikumar',
        'email' => 'dr.sasikumar@kumarcentres.com',
        'mobile_number' => '9840012345',
        'role' => UserRole::Doctor,
        'password' => Hash::make('Secret123!'),
        'is_active' => true,
    ]);

    $this->doctor = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'email' => 'dr.sasikumar@kumarcentres.com',
        'mobile_number' => '9840012345',
        'specialization_id' => $this->specialization->id,
        'default_appointment_duration' => 30,
        'is_active' => true,
    ]);

    $this->patient = Patient::create([
        'name' => 'Kavitha Nair',
        'mobile_number' => '9840055555',
        'file_number' => 'PAT-9001',
        'date_of_birth' => '1990-05-15',
        'gender' => 'F',
    ]);
});

it('allows doctor to query appointments across day, week and status filters', function () {
    Sanctum::actingAs($this->doctorUser);

    Appointment::create([
        'reference' => 'APT-DOC-01',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => today()->toDateString(),
        'start_time' => '10:00:00',
        'end_time' => '10:30:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $res = $this->getJson('/api/v1/doctor/appointments?date='.today()->toDateString());
    $res->assertOk()
        ->assertJsonStructure(['doctor', 'appointments', 'summary'])
        ->assertJsonFragment(['reference' => 'APT-DOC-01']);
});

it('allows doctor to query patients and view consolidated patient profile', function () {
    Sanctum::actingAs($this->doctorUser);

    $appointment = Appointment::create([
        'reference' => 'APT-DOC-02',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => today()->subDays(2)->toDateString(),
        'start_time' => '11:00:00',
        'end_time' => '11:30:00',
        'status' => AppointmentStatus::Completed->value,
    ]);

    $consultation = Consultation::create([
        'appointment_id' => $appointment->id,
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'remarks' => 'Patient has disc protrusion L4-L5.',
        'outcome' => 'referred_to_physio',
        'started_at' => now()->subDays(2),
        'completed_at' => now()->subDays(2),
    ]);

    PhysiotherapyReferral::create([
        'patient_id' => $this->patient->id,
        'appointment_id' => $appointment->id,
        'consultation_id' => $consultation->id,
        'referring_doctor_id' => $this->doctor->id,
        'treatment_instructions' => 'IDD therapy spinal decompression x 6 sessions',
        'status' => 'pending',
    ]);

    $listRes = $this->getJson('/api/v1/doctor/patients?search=Kavitha');
    $listRes->assertOk()
        ->assertJsonFragment(['name' => 'Kavitha Nair', 'file_number' => 'PAT-9001']);

    $profileRes = $this->getJson('/api/v1/doctor/patients/'.$this->patient->id);
    $profileRes->assertOk()
        ->assertJsonStructure(['patient', 'appointments', 'consultations', 'physiotherapy_referrals'])
        ->assertJsonFragment(['treatment_instructions' => 'IDD therapy spinal decompression x 6 sessions']);
});

it('only returns patients the logged in doctor has consulted before', function () {
    Sanctum::actingAs($this->doctorUser);

    $unconsultedPatient = Patient::create([
        'name' => 'Unconsulted Patient',
        'mobile_number' => '9998887776',
        'file_number' => 'PAT-9999',
    ]);

    Appointment::create([
        'reference' => 'APT-DOC-UNCONSULTED',
        'patient_id' => $unconsultedPatient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => today()->toDateString(),
        'start_time' => '14:00:00',
        'end_time' => '14:30:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $res = $this->getJson('/api/v1/doctor/patients');
    $res->assertOk();
    $names = collect($res->json('data'))->pluck('name');
    expect($names)->not->toContain('Unconsulted Patient');
});

it('allows doctor to view completed consultation history and filter by referral status', function () {
    Sanctum::actingAs($this->doctorUser);

    $appointment = Appointment::create([
        'reference' => 'APT-DOC-03',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => today()->subDays(1)->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '09:30:00',
        'status' => AppointmentStatus::Completed->value,
    ]);

    Consultation::create([
        'appointment_id' => $appointment->id,
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'remarks' => 'Acute lower back spasm resolved.',
        'outcome' => 'completed',
        'started_at' => now()->subDays(1),
        'completed_at' => now()->subDays(1),
    ]);

    $res = $this->getJson('/api/v1/doctor/consultations?outcome=completed');
    $res->assertOk()
        ->assertJsonFragment(['remarks' => 'Acute lower back spasm resolved.']);
});

it('allows doctor to view profile, update profile details and change password', function () {
    Sanctum::actingAs($this->doctorUser);

    $profileRes = $this->getJson('/api/v1/doctor/profile');
    $profileRes->assertOk()
        ->assertJsonFragment(['email' => 'dr.sasikumar@kumarcentres.com']);

    $updateRes = $this->putJson('/api/v1/doctor/profile', [
        'name' => 'Dr. Sasikumar M.B.B.S',
        'email' => 'dr.sasikumar@kumarcentres.com',
        'mobile_number' => '9840012345',
        'public_profile_description' => 'Senior Spine Consultant',
    ]);
    $updateRes->assertOk()
        ->assertJsonFragment(['message' => 'Profile updated successfully.']);

    expect($this->doctorUser->fresh()->name)->toBe('Dr. Sasikumar M.B.B.S');
    expect($this->doctor->fresh()->name)->toBe('Dr. Sasikumar M.B.B.S');

    $pwdRes = $this->putJson('/api/v1/doctor/password', [
        'current_password' => 'Secret123!',
        'password' => 'NewSecurePassword123!',
        'password_confirmation' => 'NewSecurePassword123!',
    ]);
    $pwdRes->assertOk()
        ->assertJsonFragment(['message' => 'Password changed successfully.']);

    expect(Hash::check('NewSecurePassword123!', $this->doctorUser->fresh()->password))->toBeTrue();
});

it('allows doctor to read clinic schedule but prevents modification', function () {
    Sanctum::actingAs($this->doctorUser);

    $res = $this->getJson('/api/v1/clinic-schedule');
    $res->assertOk()
        ->assertJsonStructure(['working_days', 'exclusions', 'doctors']);

    $adminRes = $this->getJson('/api/v1/admin/clinic-schedule');
    $adminRes->assertOk()
        ->assertJsonStructure(['working_days', 'exclusions', 'doctors']);

    // Modifying schedule must still be forbidden for doctors
    $mutateRes = $this->putJson('/api/v1/admin/clinic-schedule', [
        'days' => [],
    ]);
    $mutateRes->assertStatus(403);
});
