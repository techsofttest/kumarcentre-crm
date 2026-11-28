<?php

use App\Console\Commands\MarkNoShowAppointments;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\ReminderResponse;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use App\Services\AppointmentCheckInService;
use App\Services\AppointmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeDynamicNoShowFixture(): array
{
    $receptionist = User::factory()->create(['role' => UserRole::Receptionist, 'is_active' => true]);
    $spec = Specialization::create(['name' => 'Spine Care', 'is_active' => true]);
    $doctor = Doctor::create([
        'name' => 'Dr. CheckIn',
        'specialization_id' => $spec->id,
        'mobile_number' => '9876540001',
        'is_active' => true,
    ]);
    $patient = Patient::create([
        'name' => 'CheckIn Test Patient',
        'mobile_number' => '9876540002',
        'patient_code' => 'PAT-CHK-100',
    ]);

    return [$receptionist, $doctor, $patient];
}

function makeTestAppointment(Doctor $doctor, Patient $patient, string $date, string $startTime, AppointmentStatus $status = AppointmentStatus::Confirmed, array $extra = []): Appointment
{
    return Appointment::create(array_merge([
        'reference' => 'KC'.random_int(100000, 999999),
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'appointment_type' => AppointmentType::ReviewConsultation,
        'appointment_date' => $date,
        'start_time' => $startTime,
        'end_time' => Carbon::parse($startTime)->addMinutes(15)->format('H:i:s'),
        'status' => $status,
        'reminder_response' => ReminderResponse::NotApplicable,
    ], $extra));
}

test('todays future appointment and exact scheduled time succeed without late warning', function () {
    $tz = config('app.timezone', 'Asia/Kolkata');
    Carbon::setTestNow(Carbon::create(2026, 11, 27, 10, 0, 0, $tz));

    [$receptionist, $doctor, $patient] = makeDynamicNoShowFixture();

    $futureApt = makeTestAppointment($doctor, $patient, '2026-11-27', '10:30:00');
    $res1 = $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/appointments/{$futureApt->id}/check-in")
        ->assertOk();

    expect($res1->json('requires_confirmation'))->toBeFalse();
    expect($res1->json('check_in_type'))->toBe('on_time');
    expect($futureApt->fresh()->status)->toBe(AppointmentStatus::CheckedIn);

    $exactApt = makeTestAppointment($doctor, $patient, '2026-11-27', '10:00:00');
    $res2 = $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/appointments/{$exactApt->id}/check-in")
        ->assertOk();

    expect($res2->json('requires_confirmation'))->toBeFalse();
    expect($res2->json('check_in_type'))->toBe('on_time');

    Carbon::setTestNow();
});

test('todays past-time appointment displays identical standard warning and confirms late check-in', function () {
    $tz = config('app.timezone', 'Asia/Kolkata');
    Carbon::setTestNow(Carbon::create(2026, 11, 27, 11, 0, 0, $tz));

    [$receptionist, $doctor, $patient] = makeDynamicNoShowFixture();

    $apt10 = makeTestAppointment($doctor, $patient, '2026-11-27', '10:50:00');
    $apt45 = makeTestAppointment($doctor, $patient, '2026-11-27', '10:15:00');

    foreach ([$apt10, $apt45] as $apt) {
        $warnRes = $this->actingAs($receptionist)
            ->postJson("/api/v1/receptionist/appointments/{$apt->id}/check-in")
            ->assertOk();

        expect($warnRes->json('requires_confirmation'))->toBeTrue();
        expect($warnRes->json('warning_message'))->toBe(AppointmentCheckInService::LATE_CHECK_IN_WARNING);
        expect($apt->fresh()->status)->toBe(AppointmentStatus::Confirmed);
    }

    $confirmRes = $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/appointments/{$apt45->id}/check-in", [
            'confirm_late' => true,
            'check_in_remarks' => 'Traffic delay',
        ])
        ->assertOk();

    expect($confirmRes->json('requires_confirmation'))->toBeFalse();
    expect($confirmRes->json('check_in_type'))->toBe('late');
    expect($apt45->fresh()->status)->toBe(AppointmentStatus::CheckedIn);

    Carbon::setTestNow();
});

test('dynamic no show calculates display status without mutating database and rejects direct past check-in', function () {
    $tz = config('app.timezone', 'Asia/Kolkata');
    Carbon::setTestNow(Carbon::create(2026, 11, 27, 10, 0, 0, $tz));

    [$receptionist, $doctor, $patient] = makeDynamicNoShowFixture();

    // 1. Yesterday confirmed without check-in -> dynamic No Show, ineligible for check-in, DB untouched
    $yesterdayNoShow = makeTestAppointment($doctor, $patient, '2026-11-26', '10:00:00', AppointmentStatus::Confirmed);

    // 2. Yesterday checked in -> Checked In (not No Show)
    $yesterdayCheckedIn = makeTestAppointment($doctor, $patient, '2026-11-26', '11:00:00', AppointmentStatus::CheckedIn, [
        'checked_in_at' => Carbon::create(2026, 11, 26, 10, 55, 0, $tz),
        'checked_in_by' => $receptionist->id,
    ]);

    // 3. Yesterday completed -> Completed (not No Show)
    $yesterdayCompleted = makeTestAppointment($doctor, $patient, '2026-11-26', '12:00:00', AppointmentStatus::Completed, [
        'consultation_completed_at' => Carbon::create(2026, 11, 26, 12, 20, 0, $tz),
    ]);

    // 4. Yesterday cancelled -> Cancelled (not No Show)
    $yesterdayCancelled = makeTestAppointment($doctor, $patient, '2026-11-26', '13:00:00', AppointmentStatus::Cancelled);

    // 5. Rescheduled appointment (moved to future date) -> Confirmed (not No Show)
    $rescheduled = makeTestAppointment($doctor, $patient, '2026-11-26', '14:00:00', AppointmentStatus::Confirmed);
    app(AppointmentService::class)->reschedule($rescheduled, [
        'appointment_date' => '2026-11-28',
        'start_time' => '11:00:00',
        'end_time' => '11:15:00',
    ]);

    $listRes = $this->actingAs($receptionist)->getJson('/api/v1/receptionist/appointments?tab=all')->assertOk();
    $byId = collect($listRes->json('data'))->keyBy('id');

    expect($byId[$yesterdayNoShow->id]['is_no_show'])->toBeTrue();
    expect($byId[$yesterdayNoShow->id]['display_status'])->toBe('no_show');
    expect($byId[$yesterdayNoShow->id]['status_label'])->toBe('No Show');
    expect($byId[$yesterdayNoShow->id]['check_in_eligibility']['eligible'])->toBeFalse();
    // Database status remains untouched
    expect($yesterdayNoShow->fresh()->status)->toBe(AppointmentStatus::Confirmed);

    expect($byId[$yesterdayCheckedIn->id]['is_no_show'])->toBeFalse();
    expect($byId[$yesterdayCheckedIn->id]['status_label'])->toBe('Checked In');

    expect($byId[$yesterdayCompleted->id]['is_no_show'])->toBeFalse();
    expect($byId[$yesterdayCompleted->id]['status_label'])->toBe('Completed');

    expect($byId[$yesterdayCancelled->id]['is_no_show'])->toBeFalse();
    expect($byId[$yesterdayCancelled->id]['status_label'])->toBe('Cancelled');

    expect($byId[$rescheduled->id]['is_no_show'])->toBeFalse();
    expect($byId[$rescheduled->id]['status_label'])->toBe('Confirmed');

    // No Show tab returns yesterdayNoShow dynamically
    $noShowTab = $this->actingAs($receptionist)->getJson('/api/v1/receptionist/appointments?tab=no_show')->assertOk();
    expect(collect($noShowTab->json('data'))->pluck('id')->all())->toBe([$yesterdayNoShow->id]);

    // Direct API check-in request for previous-day appointment is rejected (422)
    $this->actingAs($receptionist)
        ->postJson("/api/v1/receptionist/appointments/{$yesterdayNoShow->id}/check-in")
        ->assertStatus(422);

    // No scheduled No Show command exists
    expect(class_exists(MarkNoShowAppointments::class))->toBeFalse();

    Carbon::setTestNow();
});
