<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\ReminderResponse;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDashboardController extends Controller
{
    /**
     * Get summary metrics for the Admin dashboard.
     */
    public function stats(): JsonResponse
    {
        $inactiveStatuses = [AppointmentStatus::Cancelled->value, AppointmentStatus::Rejected->value];

        return response()->json([
            'total_bookings' => Appointment::whereNotIn('status', $inactiveStatuses)->count(),
            'today_appointments' => Appointment::whereDate('appointment_date', today())
                ->whereNotIn('status', $inactiveStatuses)
                ->count(),
            'pending_requests' => Appointment::where('status', AppointmentStatus::PendingConfirmation->value)->count(),
            'confirmed_appointments' => Appointment::where('status', AppointmentStatus::Confirmed->value)->count(),
            'cancelled_appointments' => Appointment::whereIn('status', $inactiveStatuses)->count(),
            'patient_yes_responses' => Appointment::whereNotIn('status', $inactiveStatuses)
                ->where('reminder_response', ReminderResponse::Yes->value)
                ->count(),
            'patient_no_responses' => Appointment::whereNotIn('status', $inactiveStatuses)
                ->where('reminder_response', ReminderResponse::No->value)
                ->count(),
            'awaiting_responses' => Appointment::whereNotIn('status', $inactiveStatuses)
                ->where('reminder_response', ReminderResponse::AwaitingResponse->value)
                ->count(),
        ]);
    }

    /**
     * Get Daily Appointment Report data adhering to SRS Line 117.
     */
    public function dailyReport(Request $request): JsonResponse
    {
        $date = $request->query('date', today()->toDateString());

        $appointments = Appointment::with([
            'patient:id,name,mobile_number,file_number',
            'doctor:id,name',
        ])
            ->whereDate('appointment_date', $date)
            ->orderBy('start_time')
            ->get();

        return response()->json([
            'date' => $date,
            'count' => $appointments->count(),
            'records' => $appointments->map(fn (Appointment $apt) => [
                'reference' => $apt->reference,
                'time' => Carbon::parse($apt->start_time)->format('h:i A'),
                'patient_name' => $apt->patient?->name,
                'contact_number' => $apt->patient?->mobile_number,
                'file_number' => $apt->patient?->file_number ?? 'N/A',
                'appointment_type' => $apt->appointment_type->label(),
                'doctor_name' => $apt->doctor?->name,
                'status' => $apt->status->label(),
                'reminder_response' => $apt->reminder_response->label(),
            ]),
        ]);
    }

    /**
     * Stream CSV export of daily appointments.
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $date = $request->query('date', today()->toDateString());
        $appointments = Appointment::with(['patient', 'doctor'])
            ->whereDate('appointment_date', $date)
            ->orderBy('start_time')
            ->get();

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"appointments-{$date}.csv\"",
        ];

        $callback = function () use ($appointments) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [
                'Reference',
                'Time',
                'Patient Name',
                'Mobile Number',
                'File Number',
                'Appointment Type',
                'Doctor',
                'Status',
                'Reminder Response',
            ]);

            foreach ($appointments as $apt) {
                fputcsv($handle, [
                    $this->sanitizeCsvCell($apt->reference),
                    Carbon::parse($apt->start_time)->format('h:i A'),
                    $this->sanitizeCsvCell($apt->patient?->name),
                    $this->sanitizeCsvCell($apt->patient?->mobile_number),
                    $this->sanitizeCsvCell($apt->patient?->file_number ?? 'N/A'),
                    $this->sanitizeCsvCell($apt->appointment_type->label()),
                    $this->sanitizeCsvCell($apt->doctor?->name),
                    $this->sanitizeCsvCell($apt->status->label()),
                    $this->sanitizeCsvCell($apt->reminder_response->label()),
                ]);
            }

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Neutralize spreadsheet formula injection on user-controlled CSV cells.
     */
    private function sanitizeCsvCell(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $firstChar = $value[0];
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
