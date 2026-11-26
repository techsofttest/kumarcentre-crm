<?php

use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('admin can retrieve doctors with schedules and specializations', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $spec = Specialization::create(['name' => 'Spine Care', 'is_active' => true]);
    $doc = Doctor::create([
        'name' => 'Dr. Test Spine',
        'specialization_id' => $spec->id,
        'mobile_number' => '+919876543201',
        'default_appointment_duration' => 30,
        'is_active' => true,
    ]);

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/v1/admin/doctors');

    $response->assertOk()
        ->assertJsonStructure([
            'data',
            'specializations',
        ]);
});

test('admin can create a doctor with automatic default working schedules', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $spec = Specialization::create(['name' => 'Rehab Care', 'is_active' => true]);

    $payload = [
        'name' => 'Dr. New Specialist',
        'specialization_id' => $spec->id,
        'email' => 'new.doctor@kumarcentres.com',
        'mobile_number' => '+919876543299',
        'default_appointment_duration' => 25,
        'public_profile_description' => 'Expert in spine kinematics.',
        'is_active' => true,
        'show_on_public_booking' => true,
    ];

    $response = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/v1/admin/doctors', $payload);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Dr. New Specialist')
        ->assertJsonPath('data.default_appointment_duration', 25);

    $this->assertDatabaseHas('doctors', [
        'name' => 'Dr. New Specialist',
        'default_appointment_duration' => 25,
    ]);

    // Check that Mon-Sat schedules were created
    $createdDoc = Doctor::where('name', 'Dr. New Specialist')->first();
    expect($createdDoc->schedules()->count())->toBe(6);
});

test('admin can add date block exception for a doctor', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $spec = Specialization::create(['name' => 'Diagnostic', 'is_active' => true]);
    $doc = Doctor::create([
        'name' => 'Dr. Test Exception',
        'specialization_id' => $spec->id,
        'mobile_number' => '+919876543202',
        'default_appointment_duration' => 30,
        'is_active' => true,
    ]);

    $leaveDate = now()->addDays(5)->format('Y-m-d');

    $response = $this->actingAs($admin, 'sanctum')
        ->postJson("/api/v1/admin/doctors/{$doc->id}/exceptions", [
            'date' => $leaveDate,
            'exception_type' => 'leave',
            'reason' => 'Annual medical conference leave',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.exception_type', 'leave');

    $this->assertDatabaseHas('doctor_schedule_exceptions', [
        'doctor_id' => $doc->id,
        'exception_type' => 'leave',
    ]);
});
