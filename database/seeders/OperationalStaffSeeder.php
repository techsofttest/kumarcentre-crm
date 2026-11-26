<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class OperationalStaffSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Clinic Admin
        User::firstOrCreate(
            ['email' => 'admin@kumarcentres.com'],
            [
                'name' => 'Clinic Administrator',
                'password' => Hash::make('password123'),
                'role' => UserRole::Admin,
                'is_active' => true,
            ]
        );

        // 2. Receptionist
        User::firstOrCreate(
            ['email' => 'reception@kumarcentres.com'],
            [
                'name' => 'Front Desk Receptionist',
                'password' => Hash::make('password123'),
                'role' => UserRole::Receptionist,
                'is_active' => true,
            ]
        );

        // 3. Physiotherapist
        User::firstOrCreate(
            ['email' => 'physio@kumarcentres.com'],
            [
                'name' => 'Lead Physiotherapist',
                'password' => Hash::make('password123'),
                'role' => UserRole::Physiotherapist,
                'is_active' => true,
            ]
        );

        // 4. Doctor User
        User::firstOrCreate(
            ['email' => 'dr.sasikumar@kumarcentres.com'],
            [
                'name' => 'Dr. Sasikumar',
                'password' => Hash::make('password123'),
                'role' => UserRole::Doctor,
                'is_active' => true,
            ]
        );

        // Ensure specialization exists
        $specialization = Specialization::firstOrCreate(
            ['name' => 'Orthopedic & Spine Rehabilitation'],
            [
                'description' => 'Specialized physical and spine rehabilitation therapy',
                'is_active' => true,
            ]
        );

        // Ensure Doctor profile exists
        Doctor::firstOrCreate(
            ['name' => 'Dr. Sasikumar'],
            [
                'specialization_id' => $specialization->id,
                'email' => 'dr.sasikumar@kumarcentres.com',
                'mobile_number' => '+919876543210',
                'default_appointment_duration' => 30,
                'public_profile_description' => 'Senior Consultant Physician specializing in Orthopedic & Spine Rehabilitation.',
                'is_active' => true,
                'show_on_public_booking' => true,
            ]
        );
    }
}
