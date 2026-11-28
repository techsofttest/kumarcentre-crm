<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\ClinicBreak;
use App\Models\ClinicWorkingDay;
use App\Models\ClinicWorkingSession;
use App\Models\Doctor;
use App\Models\DoctorScheduleExclusion;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClinicScheduleController extends Controller
{
    /**
     * Get weekly common clinic schedule (days, sessions, breaks) and all active exclusions.
     */
    public function index(): JsonResponse
    {
        $workingDays = ClinicWorkingDay::with(['sessions.breaks'])
            ->orderBy('day_of_week')
            ->get();

        $exclusions = DoctorScheduleExclusion::with('doctor:id,name')
            ->whereDate('exclusion_date', '>=', today())
            ->orderBy('exclusion_date')
            ->get();

        $doctors = Doctor::where('is_active', true)->get(['id', 'name']);

        return response()->json([
            'working_days' => $workingDays,
            'exclusions' => $exclusions,
            'doctors' => $doctors,
        ]);
    }

    /**
     * Update the weekly common clinic schedule (days, operating sessions, and common breaks).
     */
    public function updateSchedule(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'array', 'size:7'],
            'days.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'days.*.is_working' => ['required', 'boolean'],
            'days.*.sessions' => ['nullable', 'array'],
            'days.*.sessions.*.start_time' => ['required', 'string'],
            'days.*.sessions.*.end_time' => ['required', 'string'],
            'days.*.sessions.*.breaks' => ['nullable', 'array'],
            'days.*.sessions.*.breaks.*.start_time' => ['required', 'string'],
            'days.*.sessions.*.breaks.*.end_time' => ['required', 'string'],
        ]);

        try {
            DB::transaction(function () use ($validated) {
                foreach ($validated['days'] as $dayData) {
                    $day = ClinicWorkingDay::updateOrCreate(
                        ['day_of_week' => $dayData['day_of_week']],
                        ['is_working' => (bool) $dayData['is_working']]
                    );

                    // Reset sessions & breaks
                    $day->sessions()->delete();

                    if ($dayData['is_working'] && ! empty($dayData['sessions'])) {
                        $normalizedSessions = [];
                        foreach ($dayData['sessions'] as $sessionData) {
                            $startTime = Carbon::parse($sessionData['start_time'])->format('H:i:s');
                            $endTime = Carbon::parse($sessionData['end_time'])->format('H:i:s');

                            if ($endTime <= $startTime) {
                                throw new \InvalidArgumentException("Session end time ({$endTime}) must be after start time ({$startTime}).");
                            }

                            $normalizedSessions[] = [
                                'start_time' => $startTime,
                                'end_time' => $endTime,
                                'breaks' => $sessionData['breaks'] ?? [],
                            ];
                        }

                        usort($normalizedSessions, fn ($a, $b) => strcmp($a['start_time'], $b['start_time']));

                        for ($i = 1; $i < count($normalizedSessions); $i++) {
                            if ($normalizedSessions[$i]['start_time'] < $normalizedSessions[$i - 1]['end_time']) {
                                throw new \InvalidArgumentException("Sessions ({$normalizedSessions[$i - 1]['start_time']} - {$normalizedSessions[$i - 1]['end_time']}) and ({$normalizedSessions[$i]['start_time']} - {$normalizedSessions[$i]['end_time']}) cannot overlap.");
                            }
                        }

                        $order = 1;
                        foreach ($normalizedSessions as $sessionData) {
                            $startTime = $sessionData['start_time'];
                            $endTime = $sessionData['end_time'];

                            $session = ClinicWorkingSession::create([
                                'clinic_working_day_id' => $day->id,
                                'start_time' => $startTime,
                                'end_time' => $endTime,
                                'sort_order' => $order++,
                            ]);

                            if (! empty($sessionData['breaks'])) {
                                foreach ($sessionData['breaks'] as $b) {
                                    $bStart = Carbon::parse($b['start_time'])->format('H:i:s');
                                    $bEnd = Carbon::parse($b['end_time'])->format('H:i:s');

                                    if ($bEnd <= $bStart) {
                                        throw new \InvalidArgumentException("Break end time ({$bEnd}) must be after start time ({$bStart}).");
                                    }

                                    if ($bStart < $startTime || $bEnd > $endTime) {
                                        throw new \InvalidArgumentException("Break ({$bStart} - {$bEnd}) must be contained within session ({$startTime} - {$endTime}).");
                                    }

                                    ClinicBreak::create([
                                        'clinic_working_session_id' => $session->id,
                                        'start_time' => $bStart,
                                        'end_time' => $bEnd,
                                    ]);
                                }
                            }
                        }
                    }
                }
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Clinic working schedule updated successfully.',
            'working_days' => ClinicWorkingDay::with(['sessions.breaks'])->orderBy('day_of_week')->get(),
        ]);
    }

    /**
     * Add a schedule exclusion (clinic-wide or doctor-specific, full-day or partial-day).
     */
    public function addExclusion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'doctor_id' => ['nullable', 'exists:doctors,id'],
            'exclusion_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['nullable', 'string'],
            'end_time' => ['nullable', 'string'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $startTime = ! empty($validated['start_time']) ? Carbon::parse($validated['start_time'])->format('H:i:s') : null;
        $endTime = ! empty($validated['end_time']) ? Carbon::parse($validated['end_time'])->format('H:i:s') : null;

        // Validation rule: both times populated or both null
        if (($startTime && ! $endTime) || (! $startTime && $endTime)) {
            return response()->json([
                'message' => 'Both start time and end time must be specified for a partial-day exclusion, or both left blank for a full-day exclusion.',
            ], 422);
        }

        if ($startTime && $endTime && $endTime <= $startTime) {
            return response()->json([
                'message' => 'End time must be after start time.',
            ], 422);
        }

        // Check for conflicting confirmed appointments to alert admin
        $conflictsQuery = Appointment::query()
            ->whereDate('appointment_date', $validated['exclusion_date'])
            ->whereIn('status', ['confirmed', 'pending_confirmation']);

        if (! empty($validated['doctor_id'])) {
            $conflictsQuery->where('doctor_id', $validated['doctor_id']);
        }

        if ($startTime && $endTime) {
            $conflictsQuery->where('start_time', '<', $endTime)
                ->where('end_time', '>', $startTime);
        }

        $conflicts = $conflictsQuery->with(['doctor:id,name', 'patient:id,name'])->get();
        $warning = null;
        if ($conflicts->isNotEmpty()) {
            $warning = "Warning: {$conflicts->count()} existing appointment(s) conflict with this exclusion. These appointments remain intact and require review.";
        }

        $exclusion = DoctorScheduleExclusion::create([
            'doctor_id' => $validated['doctor_id'] ?? null,
            'exclusion_date' => $validated['exclusion_date'],
            'start_time' => $startTime,
            'end_time' => $endTime,
            'reason' => $validated['reason'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        $exclusion->load('doctor:id,name');

        return response()->json([
            'message' => 'Schedule exclusion created successfully.',
            'warning' => $warning,
            'conflicts_count' => $conflicts->count(),
            'conflicting_appointments' => $conflicts->map(fn ($c) => [
                'reference' => $c->reference,
                'patient_name' => $c->patient?->name,
                'doctor_name' => $c->doctor?->name,
                'start_time' => $c->start_time,
            ]),
            'data' => $exclusion,
        ], 201);
    }

    /**
     * Delete an exclusion.
     */
    public function removeExclusion(int $id): JsonResponse
    {
        $exclusion = DoctorScheduleExclusion::findOrFail($id);
        $exclusion->delete();

        return response()->json([
            'message' => 'Schedule exclusion removed successfully.',
        ]);
    }
}
