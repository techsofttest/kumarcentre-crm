<?php

use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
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
        'patient_notes' => 'Severe lumbar pain',
        'internal_notes' => null,
    ]);

    $this->assertDatabaseHas('patients', [
        'mobile_number' => '+919847223456',
        'alternate_contact_number' => '+919847299999',
        'notes' => null,
    ]);

    $createdPatient = Patient::where('mobile_number', '+919847223456')->firstOrFail();
    expect($createdPatient->file_number)->toStartWith('FILE-');
});

it('allows new registration without optional alternate_contact_number, gender, or date_of_birth and hides payment fields publicly', function () {
    $date = Carbon::now('Asia/Kolkata')->next(Carbon::WEDNESDAY)->toDateString();

    $response = $this->postJson('/api/v1/public/bookings', [
        'name' => 'Minimal Registration',
        'mobile_number' => '9847998877',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '09:30',
        'notes' => 'Lower back stiffness since Monday',
    ]);

    $response->assertCreated()
        ->assertJsonPath('status', 'pending_confirmation')
        ->assertJsonMissingPath('appointment.consultation_fee')
        ->assertJsonMissingPath('appointment.payment_status')
        ->assertJsonMissingPath('appointment.paid_amount');

    $patient = Patient::where('mobile_number', '+919847998877')->firstOrFail();
    expect($patient->file_number)->toStartWith('FILE-')
        ->and($patient->alternate_contact_number)->toBeNull()
        ->and($patient->gender)->toBeNull()
        ->and($patient->date_of_birth)->toBeNull()
        ->and($patient->notes)->toBeNull();

    $this->assertDatabaseHas('appointments', [
        'patient_id' => $patient->id,
        'patient_notes' => 'Lower back stiffness since Monday',
        'internal_notes' => null,
        'status' => 'pending_confirmation',
    ]);
});

it('keeps receptionist bookings confirmed while public bookings remain pending confirmation', function () {
    $receptionist = User::factory()->create([
        'role' => UserRole::Receptionist,
        'is_active' => true,
    ]);
    $patient = Patient::create([
        'name' => 'Receptionist vs Public Patient',
        'mobile_number' => '9847123123',
        'file_number' => 'FILE-8300',
    ]);

    $date = Carbon::now('Asia/Kolkata')->next(Carbon::SATURDAY)->toDateString();

    $receptionistRes = $this->actingAs($receptionist)->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'appointment_date' => $date,
        'start_time' => '09:00',
        'internal_notes' => 'Front desk note',
    ])->assertCreated();

    expect($receptionistRes->json('appointment.status'))->toBe('confirmed');

    $publicRes = $this->postJson('/api/v1/public/bookings', [
        'name' => $patient->name,
        'mobile_number' => $patient->mobile_number,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'file_number' => $patient->file_number,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '09:30',
        'notes' => 'Patient note',
    ])->assertCreated();

    expect($publicRes->json('status'))->toBe('pending_confirmation');
});

it('persists gender and date_of_birth on new registration without requiring a file number', function () {
    $date = Carbon::now('Asia/Kolkata')->next(Carbon::WEDNESDAY)->toDateString();

    $response = $this->postJson('/api/v1/public/bookings', [
        'name' => 'Meera Krishnan',
        'mobile_number' => '+919847055443',
        'alternate_contact_number' => '9847055443',
        'gender' => 'Female',
        'date_of_birth' => '1992-05-14',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '10:00',
    ]);

    $response->assertCreated()
        ->assertJsonPath('status', 'pending_confirmation');

    $patient = Patient::where('name', 'Meera Krishnan')->firstOrFail();
    $expectedAge = Carbon::parse('1992-05-14')->age;
    expect($patient->gender)->toBe('F')
        ->and($patient->date_of_birth?->format('Y-m-d'))->toBe('1992-05-14')
        ->and($patient->age)->toBe($expectedAge)
        ->and($patient->getRawOriginal('age'))->toBe($expectedAge)
        ->and($patient->file_number)->toStartWith('FILE-');
});

it('supports mobile and file-number lookup and requires file number when multiple patients share a mobile number', function () {
    $single = Patient::create([
        'name' => 'Single Mobile Patient',
        'mobile_number' => '9847199911',
        'alternate_contact_number' => '9847199912',
        'file_number' => 'FILE-8101',
        'gender' => 'M',
        'date_of_birth' => '1988-02-10',
    ]);

    $this->postJson('/api/v1/public/patients/lookup', [
        'type' => 'mobile',
        'query' => '+919847199911',
    ])->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('patient.file_number', 'FILE-8101')
        ->assertJsonPath('patient.name', 'Single Mobile Patient')
        ->assertJsonPath('patient.gender', 'M');

    $this->postJson('/api/v1/public/patients/lookup', [
        'type' => 'file_number',
        'query' => 'FILE-8101',
    ])->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('patient.name', 'Single Mobile Patient');

    // Multiple patients sharing one mobile number
    Patient::create([
        'name' => 'Family Member One',
        'mobile_number' => '9847000111',
        'file_number' => 'FILE-8102',
    ]);
    Patient::create([
        'name' => 'Family Member Two',
        'mobile_number' => '9847000111',
        'file_number' => 'FILE-8103',
    ]);

    $this->postJson('/api/v1/public/patients/lookup', [
        'type' => 'mobile',
        'query' => '9847000111',
    ])->assertStatus(409)
        ->assertJsonPath('valid', false)
        ->assertJsonPath('multiple', true)
        ->assertJsonMissingPath('patient');
});

it('supports review consultation and procedure bookings with valid file number and rejects missing or invalid file numbers', function () {
    $patient = Patient::create([
        'name' => 'Returning Patient',
        'mobile_number' => '9847334455',
        'file_number' => 'FILE-8200',
    ]);

    $date = Carbon::now('Asia/Kolkata')->next(Carbon::THURSDAY)->toDateString();

    $this->postJson('/api/v1/public/bookings', [
        'name' => $patient->name,
        'mobile_number' => $patient->mobile_number,
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'file_number' => $patient->file_number,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '09:30',
    ])->assertCreated()
        ->assertJsonPath('status', 'pending_confirmation');

    $this->postJson('/api/v1/public/bookings', [
        'name' => $patient->name,
        'mobile_number' => $patient->mobile_number,
        'appointment_type' => AppointmentType::Procedure->value,
        'file_number' => $patient->file_number,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '10:00',
    ])->assertCreated()
        ->assertJsonPath('status', 'pending_confirmation');

    $this->postJson('/api/v1/public/bookings', [
        'name' => 'Missing File',
        'mobile_number' => '9847334455',
        'appointment_type' => AppointmentType::ReviewConsultation->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '10:30',
    ])->assertStatus(422)->assertJsonValidationErrors(['file_number']);

    $this->postJson('/api/v1/public/bookings', [
        'name' => 'Invalid File',
        'mobile_number' => '9847334455',
        'appointment_type' => AppointmentType::Procedure->value,
        'file_number' => 'FILE-DOES-NOT-EXIST',
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '10:30',
    ])->assertStatus(422)->assertJsonValidationErrors(['file_number']);
});

it('rejects inactive or non-public doctors, unavailable slots, and double bookings while hiding consultation fees', function () {
    $privateDoc = Doctor::create([
        'name' => 'Dr. Internal Only',
        'specialization_id' => $this->specialization->id,
        'mobile_number' => '9840099999',
        'consultation_fee' => '900.00',
        'default_appointment_duration' => 15,
        'is_active' => true,
        'show_on_public_booking' => false,
    ]);

    $doctorsRes = $this->getJson('/api/v1/public/doctors')->assertOk();
    $names = collect($doctorsRes->json('data'))->pluck('name')->all();
    expect($names)->toContain('Dr. Sasikumar')
        ->and($names)->not->toContain('Dr. Internal Only');
    expect($doctorsRes->json('data.0'))->not->toHaveKey('consultation_fee');

    $date = Carbon::now('Asia/Kolkata')->next(Carbon::FRIDAY)->toDateString();

    $this->postJson('/api/v1/public/bookings', [
        'name' => 'Blocked Doctor Patient',
        'mobile_number' => '9847445566',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $privateDoc->id,
        'appointment_date' => $date,
        'start_time' => '09:00',
    ])->assertStatus(422)->assertJsonValidationErrors(['doctor_id']);

    // Unavailable time outside clinic hours
    $this->postJson('/api/v1/public/bookings', [
        'name' => 'Late Night Patient',
        'mobile_number' => '9847445566',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '23:00',
    ])->assertStatus(422);

    // First booking succeeds; second booking for same doctor/date/slot is blocked
    $first = $this->postJson('/api/v1/public/bookings', [
        'name' => 'First Patient',
        'mobile_number' => '9847556677',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '11:00',
    ])->assertCreated();

    $second = $this->postJson('/api/v1/public/bookings', [
        'name' => 'Second Patient',
        'mobile_number' => '9847667788',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '11:00',
    ])->assertStatus(422);

    expect($first->json('reference'))->not->toBeNull();
});
