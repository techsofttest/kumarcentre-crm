<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class RealisticAppointmentSeeder extends Seeder
{
    public function run(): void
    {
        $doctor = Doctor::first();
        if (! $doctor) {
            return;
        }

        $physio = User::where('role', 'physiotherapist')->first();
        $admin = User::where('role', 'admin')->first();

        $patientsData = [
            ['name' => 'Anjali Nair', 'mobile_number' => '+919847112345', 'file_number' => 'FILE-1001', 'email' => 'anjali.nair@example.com'],
            ['name' => 'Rahul Menon', 'mobile_number' => '+919847223456', 'file_number' => 'FILE-1002', 'email' => 'rahul.menon@example.com'],
            ['name' => 'Anoop Kumar', 'mobile_number' => '+919847334567', 'file_number' => 'FILE-1003', 'email' => 'anoop.kumar@example.com'],
            ['name' => 'Vishnu Namboothiri', 'mobile_number' => '+919847445678', 'file_number' => 'FILE-1004', 'email' => 'vishnu.n@example.com'],
            ['name' => 'Priya Varma', 'mobile_number' => '+919847556789', 'file_number' => 'FILE-1005', 'email' => 'priya.varma@example.com'],
            ['name' => 'Deepa Pillai', 'mobile_number' => '+919847667890', 'file_number' => 'FILE-1006', 'email' => 'deepa.pillai@example.com'],
            ['name' => 'Arjun Kurup', 'mobile_number' => '+919847778901', 'file_number' => 'FILE-1007', 'email' => 'arjun.kurup@example.com'],
        ];

        $today = Carbon::today()->format('Y-m-d');
        $tomorrow = Carbon::tomorrow()->format('Y-m-d');
        $yesterday = Carbon::yesterday()->format('Y-m-d');

        $appointments = [
            [
                'p_idx' => 0,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::NewRegistration,
                'date' => $today,
                'start' => '09:30:00',
                'end' => '10:00:00',
                'status' => AppointmentStatus::Confirmed,
                'physio' => null,
                'notes' => 'Severe lower back lumbar spine pain radiating to left leg.',
            ],
            [
                'p_idx' => 1,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::Procedure,
                'date' => $today,
                'start' => '10:00:00',
                'end' => '10:45:00',
                'status' => AppointmentStatus::Confirmed,
                'physio' => $physio?->id,
                'notes' => 'Prescribed 4 sessions IDD Therapy and Warming Massage.',
            ],
            [
                'p_idx' => 2,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::ReviewConsultation,
                'date' => $today,
                'start' => '10:45:00',
                'end' => '11:15:00',
                'status' => AppointmentStatus::PendingConfirmation,
                'physio' => null,
                'notes' => 'Follow up review on cervical lordosis correction.',
            ],
            [
                'p_idx' => 3,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::Procedure,
                'date' => $today,
                'start' => '11:30:00',
                'end' => '12:15:00',
                'status' => AppointmentStatus::Confirmed,
                'physio' => $physio?->id,
                'notes' => 'Laser Treatment for chronic thoracic stiffness.',
            ],
            [
                'p_idx' => 4,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::NewRegistration,
                'date' => $tomorrow,
                'start' => '09:30:00',
                'end' => '10:00:00',
                'status' => AppointmentStatus::Confirmed,
                'physio' => null,
                'notes' => 'Initial consultation for disc prolapse evaluation.',
            ],
            [
                'p_idx' => 5,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::NewRegistration,
                'date' => $tomorrow,
                'start' => '10:15:00',
                'end' => '10:45:00',
                'status' => AppointmentStatus::PendingConfirmation,
                'physio' => null,
                'notes' => 'Online booking request submitted via patient portal.',
            ],
            [
                'p_idx' => 6,
                'ref' => 'KC-'.rand(100000, 999999),
                'type' => AppointmentType::Procedure,
                'date' => $yesterday,
                'start' => '14:00:00',
                'end' => '14:45:00',
                'status' => AppointmentStatus::Cancelled,
                'physio' => null,
                'notes' => 'Patient called unable to travel due to fever.',
                'cancel_reason' => 'Patient medical emergency / requested cancellation.',
            ],
        ];

        foreach ($appointments as $apt) {
            $pData = $patientsData[$apt['p_idx']];
            $patient = Patient::firstOrCreate(
                ['file_number' => $pData['file_number']],
                [
                    'name' => $pData['name'],
                    'mobile_number' => $pData['mobile_number'],
                    'email' => $pData['email'],
                ]
            );

            Appointment::firstOrCreate(
                ['reference' => $apt['ref']],
                [
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'assigned_physio_id' => $apt['physio'],
                    'appointment_type' => $apt['type'],
                    'appointment_date' => $apt['date'],
                    'start_time' => $apt['start'],
                    'end_time' => $apt['end'],
                    'status' => $apt['status'],
                    'internal_notes' => $apt['notes'],
                    'cancellation_reason' => $apt['cancel_reason'] ?? null,
                    'created_by' => $admin?->id,
                    'confirmed_by' => $apt['status'] === AppointmentStatus::Confirmed ? $admin?->id : null,
                    'confirmed_at' => $apt['status'] === AppointmentStatus::Confirmed ? now() : null,
                ]
            );
        }
    }
}
