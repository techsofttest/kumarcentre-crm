<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('allows admin, receptionist, physiotherapist, and doctor to change their own password', function (UserRole $role) {
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
        'password' => Hash::make('OldPassword123'),
    ]);

    $this->actingAs($user)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Password changed successfully.');

    expect(Hash::check('NewPassword456', $user->fresh()->password))->toBeTrue();

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'NewPassword456',
    ])->assertOk();
})->with([
    'admin' => [UserRole::Admin],
    'receptionist' => [UserRole::Receptionist],
    'physiotherapist' => [UserRole::Physiotherapist],
    'doctor' => [UserRole::Doctor],
]);

it('rejects password change when current password is incorrect', function () {
    $user = User::factory()->create([
        'role' => UserRole::Receptionist,
        'is_active' => true,
        'password' => Hash::make('CorrectPass123'),
    ]);

    $this->actingAs($user)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'WrongPass999',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['current_password']);
});

it('validates minimum length, confirmation, and authentication for password change', function () {
    $this->putJson('/api/v1/auth/password', [
        'current_password' => 'OldPassword123',
        'password' => 'NewPassword456',
        'password_confirmation' => 'NewPassword456',
    ])->assertUnauthorized();

    $user = User::factory()->create([
        'role' => UserRole::Admin,
        'is_active' => true,
        'password' => Hash::make('OldPassword123'),
    ]);

    $this->actingAs($user)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'short',
            'password_confirmation' => 'mismatch',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['password']);
});
