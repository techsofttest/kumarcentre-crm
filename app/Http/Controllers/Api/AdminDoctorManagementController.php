<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\DoctorScheduleBreak;
use App\Models\DoctorScheduleException;
use App\Models\Specialization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminDoctorManagementController extends Controller
{
    /**
     * List all doctors with their specialization, working schedules, and exception blocks.
     */
    public function index(): JsonResponse
    {
        $doctors = Doctor::with([
            'user:id,email',
            'specialization:id,name',
            'schedules' => function ($q) {
                $q->orderBy('day_of_week')->with('breaks');
            },
            'exceptions' => function ($q) {
                $q->where('date', '>=', today())->orderBy('date');
            },
        ])->get();

        $specializations = Specialization::where('is_active', true)->get(['id', 'name']);

        $doctors->each(function (Doctor $doc) {
            $doc->setAttribute('login_email', $doc->user?->email);
        });

        return response()->json([
            'data' => $doctors,
            'specializations' => $specializations,
        ]);
    }

    /**
     * Create a new doctor profile with basic schedules.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'specialization_id' => ['required', 'exists:specializations,id'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile_number' => ['nullable', 'string', 'max:20'],
            'default_appointment_duration' => ['required', 'integer', 'min:5', 'max:120'],
            'consultation_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'public_profile_description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
            'show_on_public_booking' => ['boolean'],
        ]);

        $doctor = DB::transaction(function () use ($validated) {
            $doc = Doctor::create([
                'name' => trim($validated['name']),
                'specialization_id' => $validated['specialization_id'],
                'mobile_number' => $validated['mobile_number'] ?? null,
                'default_appointment_duration' => $validated['default_appointment_duration'],
                'consultation_fee' => number_format(round((float) ($validated['consultation_fee'] ?? 0), 2), 2, '.', ''),
                'public_profile_description' => $validated['public_profile_description'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'show_on_public_booking' => $validated['show_on_public_booking'] ?? true,
            ]);

            // Create default Mon-Sat 09:00 - 17:00 schedule with 13:00 - 14:00 lunch break
            for ($day = 1; $day <= 6; $day++) {
                $schedule = DoctorSchedule::create([
                    'doctor_id' => $doc->id,
                    'day_of_week' => $day,
                    'is_working' => true,
                    'period_start' => '09:00:00',
                    'period_end' => '17:00:00',
                    'sort_order' => 1,
                ]);

                DoctorScheduleBreak::create([
                    'doctor_schedule_id' => $schedule->id,
                    'break_start' => '13:00:00',
                    'break_end' => '14:00:00',
                ]);
            }

            return $doc;
        });

        return response()->json([
            'message' => "Doctor {$doctor->name} created successfully with default working schedules.",
            'data' => $doctor->load(['specialization', 'schedules.breaks', 'exceptions']),
        ], 201);
    }

    /**
     * Update doctor profile details.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $doctor = Doctor::findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'specialization_id' => ['sometimes', 'required', 'exists:specializations,id'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile_number' => ['nullable', 'string', 'max:20'],
            'default_appointment_duration' => ['sometimes', 'required', 'integer', 'min:5', 'max:120'],
            'consultation_fee' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999.99'],
            'public_profile_description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
            'show_on_public_booking' => ['boolean'],
        ]);

        unset($validated['email']);
        if (array_key_exists('consultation_fee', $validated)) {
            $validated['consultation_fee'] = number_format(round((float) $validated['consultation_fee'], 2), 2, '.', '');
        }

        $doctor->update($validated);

        return response()->json([
            'message' => "Doctor {$doctor->name} updated successfully.",
            'data' => $doctor->load(['specialization', 'schedules.breaks', 'exceptions']),
        ]);
    }

    /**
     * Update weekly working days, hours, and breaks for a specific doctor.
     */
    public function updateSchedules(Request $request, int $id): JsonResponse
    {
        $doctor = Doctor::findOrFail($id);

        $validated = $request->validate([
            'schedules' => ['required', 'array'],
            'schedules.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'schedules.*.is_working' => ['required', 'boolean'],
            'schedules.*.period_start' => ['required', 'string'],
            'schedules.*.period_end' => ['required', 'string'],
            'schedules.*.breaks' => ['nullable', 'array'],
            'schedules.*.breaks.*.break_start' => ['required', 'string'],
            'schedules.*.breaks.*.break_end' => ['required', 'string'],
        ]);

        DB::transaction(function () use ($doctor, $validated) {
            foreach ($validated['schedules'] as $sData) {
                $schedule = DoctorSchedule::updateOrCreate(
                    [
                        'doctor_id' => $doctor->id,
                        'day_of_week' => $sData['day_of_week'],
                    ],
                    [
                        'is_working' => $sData['is_working'],
                        'period_start' => Carbon::parse($sData['period_start'])->format('H:i:s'),
                        'period_end' => Carbon::parse($sData['period_end'])->format('H:i:s'),
                        'sort_order' => 1,
                    ]
                );

                // Re-sync breaks
                $schedule->breaks()->delete();
                if (! empty($sData['breaks'])) {
                    foreach ($sData['breaks'] as $b) {
                        DoctorScheduleBreak::create([
                            'doctor_schedule_id' => $schedule->id,
                            'break_start' => Carbon::parse($b['break_start'])->format('H:i:s'),
                            'break_end' => Carbon::parse($b['break_end'])->format('H:i:s'),
                        ]);
                    }
                }
            }
        });

        return response()->json([
            'message' => "Schedules for {$doctor->name} updated successfully.",
            'data' => $doctor->load(['specialization', 'schedules.breaks', 'exceptions']),
        ]);
    }

    /**
     * Add a date block / leave / emergency exception for a doctor.
     */
    public function addException(Request $request, int $id): JsonResponse
    {
        $doctor = Doctor::findOrFail($id);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'exception_type' => ['required', 'string', 'in:leave,holiday,blocked,custom_hours'],
            'reason' => ['nullable', 'string', 'max:500'],
            'start_time' => ['nullable', 'string'],
            'end_time' => ['nullable', 'string'],
        ]);

        $exception = DoctorScheduleException::create([
            'doctor_id' => $doctor->id,
            'date' => $validated['date'],
            'exception_type' => $validated['exception_type'],
            'reason' => $validated['reason'] ?? null,
            'start_time' => ! empty($validated['start_time']) ? Carbon::parse($validated['start_time'])->format('H:i:s') : null,
            'end_time' => ! empty($validated['end_time']) ? Carbon::parse($validated['end_time'])->format('H:i:s') : null,
        ]);

        return response()->json([
            'message' => 'Date block / schedule exception created successfully.',
            'data' => $exception,
        ], 201);
    }

    /**
     * Delete an exception / unblock date.
     */
    public function removeException(int $id, int $exceptionId): JsonResponse
    {
        $exception = DoctorScheduleException::where('doctor_id', $id)
            ->where('id', $exceptionId)
            ->firstOrFail();

        $exception->delete();

        return response()->json([
            'message' => 'Schedule exception deleted successfully.',
        ]);
    }

    /**
     * Reset a doctor's login password (Super Admin / Admin).
     */
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $doctor = Doctor::findOrFail($id);

        $user = $this->matchDoctorUser($doctor, User::where('role', 'doctor')->get(['id', 'name', 'email']));

        if (! $user) {
            return response()->json([
                'message' => 'No user account found for this doctor.',
            ], 404);
        }

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        return response()->json([
            'message' => "Password reset successfully for {$doctor->name}.",
        ]);
    }

    /**
     * Match a Doctor record to its corresponding login User record.
     *
     * @param  Collection<int, User>  $doctorUsers
     */
    private function matchDoctorUser(Doctor $doctor, Collection $doctorUsers): ?User
    {
        if ($doctor->user_id) {
            $linked = $doctorUsers->firstWhere('id', $doctor->user_id);
            if ($linked) {
                return $linked;
            }
        }

        $cleanName = trim((string) preg_replace('/^dr\.?\s*/i', '', $doctor->name));
        if ($cleanName !== '') {
            return $doctorUsers->first(fn (User $u) => stripos($u->name, $cleanName) !== false);
        }

        return null;
    }
}
