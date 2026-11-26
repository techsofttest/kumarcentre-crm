<?php

namespace Database\Seeders;

use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\DoctorScheduleBreak;
use App\Models\Specialization;
use Illuminate\Database\Seeder;

class RealisticDoctorScheduleSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Ensure Specializations
        $ortho = Specialization::firstOrCreate(
            ['name' => 'Orthopedic & Spine Rehabilitation'],
            ['description' => 'Comprehensive spinal alignment and surgical/non-surgical rehab', 'is_active' => true]
        );

        $general = Specialization::firstOrCreate(
            ['name' => 'General Medicine & Diagnostic Review'],
            ['description' => 'General clinical evaluation and chronic disease management', 'is_active' => true]
        );

        $physioSpec = Specialization::firstOrCreate(
            ['name' => 'Physical Therapy & Rehabilitation'],
            ['description' => 'Physiotherapy, electrotherapy, and decompression', 'is_active' => true]
        );

        // 2. Ensure Clinicians/Doctors
        $doctorsData = [
            [
                'name' => 'Dr. Sasikumar',
                'spec_id' => $ortho->id,
                'email' => 'dr.sasikumar@kumarcentres.com',
                'mobile' => '+919876543210',
                'duration' => 30,
                'description' => 'Senior Consultant Spine Specialist & Orthopedic Rehabilitation.',
            ],
            [
                'name' => 'Dr. Malini Sasikumar',
                'spec_id' => $ortho->id,
                'email' => 'dr.malini@kumarcentres.com',
                'mobile' => '+919876543211',
                'duration' => 30,
                'description' => 'Consultant Physician & Regenerative Therapy Specialist.',
            ],
            [
                'name' => 'Dr. Sruthi Sasikumar',
                'spec_id' => $general->id,
                'email' => 'dr.sruthi@kumarcentres.com',
                'mobile' => '+919876543212',
                'duration' => 30,
                'description' => 'Consultant Physician specializing in diagnostic medicine.',
            ],
            [
                'name' => 'Dr. Sreenath',
                'spec_id' => $general->id,
                'email' => 'dr.sreenath@kumarcentres.com',
                'mobile' => '+919876543213',
                'duration' => 20,
                'description' => 'Duty Physician & Clinical Officer.',
            ],
        ];

        foreach ($doctorsData as $dData) {
            $doc = Doctor::firstOrCreate(
                ['name' => $dData['name']],
                [
                    'specialization_id' => $dData['spec_id'],
                    'email' => $dData['email'],
                    'mobile_number' => $dData['mobile'],
                    'default_appointment_duration' => $dData['duration'],
                    'public_profile_description' => $dData['description'],
                    'is_active' => true,
                    'show_on_public_booking' => true,
                ]
            );

            // Configure Monday to Saturday schedules (days 1 to 6)
            for ($day = 1; $day <= 6; $day++) {
                $schedule = DoctorSchedule::firstOrCreate(
                    [
                        'doctor_id' => $doc->id,
                        'day_of_week' => $day,
                    ],
                    [
                        'is_working' => true,
                        'period_start' => '09:00:00',
                        'period_end' => '17:00:00',
                        'sort_order' => 1,
                    ]
                );

                // Add 1-hour lunch break (13:00 - 14:00)
                DoctorScheduleBreak::firstOrCreate(
                    [
                        'doctor_schedule_id' => $schedule->id,
                        'break_start' => '13:00:00',
                        'break_end' => '14:00:00',
                    ]
                );
            }
        }
    }
}
