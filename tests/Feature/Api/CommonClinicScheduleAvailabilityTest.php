<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\ClinicBreak;
use App\Models\ClinicWorkingDay;
use App\Models\ClinicWorkingSession;
use App\Models\Doctor;
use App\Models\DoctorScheduleExclusion;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use App\Services\DoctorAvailabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->specialization = Specialization::create([
        'name' => 'Orthopedics & Spine',
        'is_active' => true,
    ]);

    $this->doctorA = Doctor::create([
        'name' => 'Dr. Sasikumar',
        'specialization_id' => $this->specialization->id,
        'mobile_number' => '9840012345',
        'email' => 'dr.sasikumar@kumarcentres.com',
        'default_appointment_duration' => 30,
        'is_active' => true,
        'show_on_public_booking' => true,
    ]);

    $this->doctorB = Doctor::create([
        'name' => 'Dr. Malini Sasikumar',
        'specialization_id' => $this->specialization->id,
        'mobile_number' => '9840054321',
        'email' => 'dr.malini@kumarcentres.com',
        'default_appointment_duration' => 30,
        'is_active' => true,
        'show_on_public_booking' => true,
    ]);

    $this->patient = Patient::create([
        'name' => 'Anjali Nair',
        'mobile_number' => '+919847112345',
        'file_number' => 'FILE-1001',
    ]);

    $this->receptionist = User::factory()->create([
        'name' => 'Front Desk Receptionist',
        'email' => 'reception@kumarcentres.com',
        'role' => UserRole::Receptionist,
        'is_active' => true,
    ]);

    // Setup Common Clinic Schedule: Monday (1) 09:00 - 17:00 with lunch break 13:00 - 14:00
    // Ensure all days 0-6 exist and update them to standard test schedule
    for ($d = 0; $d <= 6; $d++) {
        $day = ClinicWorkingDay::firstOrCreate(
            ['day_of_week' => $d],
            ['is_working' => ($d >= 1 && $d <= 6)]
        );

        $day->update(['is_working' => ($d >= 1 && $d <= 6)]);
        $day->sessions()->delete();

        if ($d >= 1 && $d <= 6) {
            $session = ClinicWorkingSession::create([
                'clinic_working_day_id' => $day->id,
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'sort_order' => 1,
            ]);

            ClinicBreak::create([
                'clinic_working_session_id' => $session->id,
                'start_time' => '13:00:00',
                'end_time' => '14:00:00',
            ]);
        }
    }

    $this->availabilityService = app(DoctorAvailabilityService::class);
});

it('Doctor A and Doctor B follow the same common clinic working hours', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);
    $slotsB = $this->availabilityService->getSlotsForDate($this->doctorB, $nextMonday);

    expect(count($slotsA))->toBeGreaterThan(0)
        ->and(count($slotsA))->toBe(count($slotsB))
        ->and($slotsA[0]['start_time_24'])->toBe('09:00:00')
        ->and($slotsB[0]['start_time_24'])->toBe('09:00:00');
});

it('both doctors have the same common lunch breaks excluded from available slots', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);

    // No slot should start between 13:00:00 and 13:30:00
    $lunchSlots = collect($slotsA)->filter(fn ($s) => $s['start_time_24'] >= '13:00:00' && $s['start_time_24'] < '14:00:00');
    expect($lunchSlots)->toBeEmpty();
});

it('a clinic-wide full-day exclusion makes all doctors unavailable', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Add clinic-wide exclusion (doctor_id = null)
    DoctorScheduleExclusion::create([
        'doctor_id' => null,
        'exclusion_date' => $nextMonday->toDateString(),
        'start_time' => null,
        'end_time' => null,
        'reason' => 'National Holiday / Clinic Closed',
    ]);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);
    $slotsB = $this->availabilityService->getSlotsForDate($this->doctorB, $nextMonday);

    expect($slotsA)->toBeEmpty()
        ->and($slotsB)->toBeEmpty();
});

it('a doctor-specific full-day exclusion affects only that doctor', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Doctor A on leave
    DoctorScheduleExclusion::create([
        'doctor_id' => $this->doctorA->id,
        'exclusion_date' => $nextMonday->toDateString(),
        'start_time' => null,
        'end_time' => null,
        'reason' => 'Annual Doctor Leave',
    ]);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);
    $slotsB = $this->availabilityService->getSlotsForDate($this->doctorB, $nextMonday);

    expect($slotsA)->toBeEmpty()
        ->and(count($slotsB))->toBeGreaterThan(0);
});

it('a doctor-specific partial-day exclusion removes only the affected slots for that doctor', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Doctor A unavailable 10:00 to 12:00
    DoctorScheduleExclusion::create([
        'doctor_id' => $this->doctorA->id,
        'exclusion_date' => $nextMonday->toDateString(),
        'start_time' => '10:00:00',
        'end_time' => '12:00:00',
        'reason' => 'Hospital Board Meeting',
    ]);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);
    $slotsB = $this->availabilityService->getSlotsForDate($this->doctorB, $nextMonday);

    // Doctor A should have 0 slots between 10:00 and 12:00
    $blockedA = collect($slotsA)->filter(fn ($s) => $s['start_time_24'] >= '10:00:00' && $s['start_time_24'] < '12:00:00');
    expect($blockedA)->toBeEmpty();

    // Doctor B should still have slots between 10:00 and 12:00
    $blockedB = collect($slotsB)->filter(fn ($s) => $s['start_time_24'] >= '10:00:00' && $s['start_time_24'] < '12:00:00');
    expect($blockedB->count())->toBeGreaterThan(0);
});

it('a clinic-wide partial-day exclusion affects all doctors', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Clinic-wide maintenance 15:00 to 17:00
    DoctorScheduleExclusion::create([
        'doctor_id' => null,
        'exclusion_date' => $nextMonday->toDateString(),
        'start_time' => '15:00:00',
        'end_time' => '17:00:00',
        'reason' => 'Power Backup Maintenance',
    ]);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);
    $slotsB = $this->availabilityService->getSlotsForDate($this->doctorB, $nextMonday);

    $blockedA = collect($slotsA)->filter(fn ($s) => $s['start_time_24'] >= '15:00:00');
    $blockedB = collect($slotsB)->filter(fn ($s) => $s['start_time_24'] >= '15:00:00');

    expect($blockedA)->toBeEmpty()
        ->and($blockedB)->toBeEmpty();
});

it('existing appointments are marked unavailable in available slots', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    Appointment::create([
        'reference' => 'APT-EXISTING',
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctorA->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $nextMonday->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '09:30:00',
        'status' => AppointmentStatus::Confirmed->value,
    ]);

    $slotsA = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday);

    $slot0900 = collect($slotsA)->firstWhere('start_time_24', '09:00:00');
    expect($slot0900['is_available'])->toBeFalse();

    $slot0930 = collect($slotsA)->firstWhere('start_time_24', '09:30:00');
    expect($slot0930['is_available'])->toBeTrue();
});

it('respects appointment duration configurable by appointment type', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Procedure = 45 mins
    $procedureSlots = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday, AppointmentType::Procedure);
    expect($procedureSlots[0]['start_time_24'])->toBe('09:00:00')
        ->and($procedureSlots[0]['end_time_24'])->toBe('09:45:00');

    // Review Consultation = 15 mins
    $reviewSlots = $this->availabilityService->getSlotsForDate($this->doctorA, $nextMonday, AppointmentType::ReviewConsultation);
    expect($reviewSlots[0]['start_time_24'])->toBe('09:00:00')
        ->and($reviewSlots[0]['end_time_24'])->toBe('09:15:00');
});

it('prevents appointments from starting on or overlapping common breaks', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Lunch break is 13:00 to 14:00
    $validation = $this->availabilityService->validateSlot(
        $this->doctorA,
        $nextMonday,
        '13:00:00',
        '13:30:00'
    );

    expect($validation['valid'])->toBeFalse()
        ->and($validation['reason'])->toContain('break');
});

it('prevents appointments extending beyond the working session end time', function () {
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // Session ends at 17:00:00
    $validation = $this->availabilityService->validateSlot(
        $this->doctorA,
        $nextMonday,
        '16:45:00',
        '17:15:00'
    );

    expect($validation['valid'])->toBeFalse()
        ->and($validation['reason'])->toContain('outside clinic working hours');
});

it('both public booking and receptionist endpoints reflect common schedule availability', function () {
    Sanctum::actingAs($this->receptionist);
    $nextMonday = Carbon::now()->next(Carbon::MONDAY);

    // 1. Public slots endpoint
    $publicRes = $this->getJson("/api/v1/public/doctors/{$this->doctorA->id}/slots?date={$nextMonday->toDateString()}");
    $publicRes->assertOk();
    $publicSlots = $publicRes->json('slots');
    expect(count($publicSlots))->toBeGreaterThan(0);

    // 2. Receptionist creates booking at 09:00
    $this->postJson('/api/v1/receptionist/appointments', [
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctorA->id,
        'appointment_type' => AppointmentType::NewRegistration->value,
        'appointment_date' => $nextMonday->toDateString(),
        'start_time' => '09:00:00',
    ])->assertCreated();

    // 3. Immediately verify 09:00 slot is marked unavailable
    $recheck = $this->getJson("/api/v1/public/doctors/{$this->doctorA->id}/slots?date={$nextMonday->toDateString()}");
    $recheckSlot0900 = collect($recheck->json('slots'))->firstWhere('start_time_24', '09:00:00');
    expect($recheckSlot0900['is_available'])->toBeFalse();
});
