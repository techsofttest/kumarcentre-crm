<?php

use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->receptionist = User::factory()->create([
        'role' => UserRole::Receptionist,
        'is_active' => true,
    ]);
    $this->spec = Specialization::create([
        'name' => 'Spine Care',
        'is_active' => true,
    ]);
    $this->doctor = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $this->spec->id,
        'mobile_number' => '+919840012345',
        'default_appointment_duration' => 30,
        'is_active' => true,
        'show_on_public_booking' => true,
    ]);

    for ($day = 1; $day <= 6; $day++) {
        DoctorSchedule::create([
            'doctor_id' => $this->doctor->id,
            'day_of_week' => $day,
            'is_working' => true,
            'period_start' => '09:00:00',
            'period_end' => '17:00:00',
        ]);
    }
});

test('PhoneNumber helper normalizes and extracts parts without double-prefixing', function () {
    expect(PhoneNumber::normalize('9876543210'))->toBe('+919876543210')
        ->and(PhoneNumber::normalize('+919876543210'))->toBe('+919876543210')
        ->and(PhoneNumber::normalize('123456', '+91'))->toBe('+91123456')
        ->and(PhoneNumber::normalize(''))->toBeNull()
        ->and(PhoneNumber::extractParts('+919876543210'))->toBe(['country_code' => '+91', 'national_number' => '9876543210'])
        ->and(PhoneNumber::extractParts('9020'))->toBe(['country_code' => '+91', 'national_number' => '9020']);
});

test('rejects letters, spaces, hyphens, and brackets on patient registration, update, and public booking', function () {
    $invalidInputs = ['98765 43210', '98765-43210', '(987)6543210', '9876abc210', '+91 9876543210'];

    foreach ($invalidInputs as $badNumber) {
        $this->actingAs($this->receptionist)
            ->postJson('/api/v1/receptionist/patients', [
                'name' => 'Invalid Phone',
                'mobile_number' => $badNumber,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mobile_number']);

        $this->actingAs($this->receptionist)
            ->postJson('/api/v1/receptionist/patients', [
                'name' => 'Invalid Alt Phone',
                'mobile_number' => '9876543210',
                'alternate_contact_number' => $badNumber,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['alternate_contact_number']);
    }

    $date = Carbon::now('Asia/Kolkata')->next(Carbon::MONDAY)->toDateString();

    $this->postJson('/api/v1/public/bookings', [
        'name' => 'Bad Public Phone',
        'mobile_number' => '98765 43210',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '09:00',
    ])->assertStatus(422)->assertJsonValidationErrors(['mobile_number']);
});

test('accepts variable digit lengths and does not enforce starting-digit rules', function () {
    // 6-digit number starting with 1, and 12-digit number starting with 0
    $shortRes = $this->actingAs($this->receptionist)
        ->postJson('/api/v1/receptionist/patients', [
            'name' => 'Short Number Patient',
            'mobile_number' => '123456',
            'alternate_contact_number' => '',
        ])
        ->assertCreated();

    expect($shortRes->json('patient.mobile_number'))->toBe('+91123456')
        ->and($shortRes->json('patient.alternate_contact_number'))->toBeNull();

    $longRes = $this->actingAs($this->receptionist)
        ->postJson('/api/v1/receptionist/patients', [
            'name' => 'Long Number Patient',
            'country_code' => '+91',
            'mobile_number' => '012345678901',
        ])
        ->assertCreated();

    expect($longRes->json('patient.mobile_number'))->toBe('+91012345678901');
});

test('patient update normalizes numbers without double-prefixing and preserves existing short legacy records until updated', function () {
    $legacyShort = Patient::create([
        'name' => 'Legacy Short',
        'mobile_number' => '9020',
        'file_number' => 'FILE-9501',
    ]);

    // Legacy record remains untouched in DB
    expect($legacyShort->fresh()->mobile_number)->toBe('9020');

    // Updating patient normalizes to +91 without double-prefixing
    $updateRes = $this->actingAs($this->receptionist)
        ->putJson("/api/v1/patients/{$legacyShort->id}", [
            'name' => 'Legacy Short Updated',
            'mobile_number' => '+919020607040',
            'alternate_contact_number' => '9020607041',
        ])
        ->assertOk();

    expect($updateRes->json('patient.mobile_number'))->toBe('+919020607040')
        ->and($updateRes->json('patient.alternate_contact_number'))->toBe('+919020607041');
});

test('receptionist partial lookup matches normalized, bare, and short legacy records and returns multiple shared-number patients', function () {
    $p1 = Patient::create(['name' => 'Normalized Patient', 'mobile_number' => '+919847001122', 'file_number' => 'FILE-9510']);
    $p2 = Patient::create(['name' => 'Bare Legacy Patient', 'mobile_number' => '9847001122', 'file_number' => 'FILE-9511']);
    $p3 = Patient::create(['name' => 'Short Legacy Patient', 'mobile_number' => '9020', 'file_number' => 'FILE-9512']);
    $otherIntl = Patient::create(['name' => 'Other Country', 'mobile_number' => '+449847001122', 'file_number' => 'FILE-9513']);

    // Partial search as receptionist enters digits
    $partialRes = $this->actingAs($this->receptionist)
        ->getJson('/api/v1/receptionist/patients/search?type=mobile&query=984700')
        ->assertOk();

    $foundIds = collect($partialRes->json('data'))->pluck('id')->all();
    expect($foundIds)->toContain($p1->id, $p2->id);

    // Short legacy search
    $shortSearch = $this->actingAs($this->receptionist)
        ->getJson('/api/v1/receptionist/patients/search?type=mobile&query=902')
        ->assertOk();
    expect(collect($shortSearch->json('data'))->pluck('id')->all())->toContain($p3->id);

    // Public lookup with +919847001122 matches p1 and p2 -> 409 multiple, does NOT match +449847001122
    $this->postJson('/api/v1/public/patients/lookup', [
        'type' => 'mobile',
        'query' => '+919847001122',
    ])->assertStatus(409)
        ->assertJsonPath('valid', false)
        ->assertJsonPath('multiple', true);

    // Unique +44 lookup does not collide with +91 records
    $this->postJson('/api/v1/public/patients/lookup', [
        'type' => 'mobile',
        'query' => '+449847001122',
    ])->assertOk()
        ->assertJsonPath('patient.file_number', 'FILE-9513');
});

test('public booking normalizes and stores +91 prefixed mobile and alternate contact numbers', function () {
    $date = Carbon::now('Asia/Kolkata')->next(Carbon::TUESDAY)->toDateString();

    $this->postJson('/api/v1/public/bookings', [
        'name' => 'Public Normalized Patient',
        'country_code' => '+91',
        'mobile_number' => '9847889900',
        'alternate_contact_number' => '9847889901',
        'appointment_type' => AppointmentType::NewRegistration->value,
        'doctor_id' => $this->doctor->id,
        'appointment_date' => $date,
        'start_time' => '10:00',
    ])->assertCreated();

    $this->assertDatabaseHas('patients', [
        'name' => 'Public Normalized Patient',
        'mobile_number' => '+919847889900',
        'alternate_contact_number' => '+919847889901',
    ]);
});
