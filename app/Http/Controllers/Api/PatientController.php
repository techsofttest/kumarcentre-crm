<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use App\Services\PatientService;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PatientController extends Controller
{
    public function __construct(
        protected PatientService $patientService
    ) {}

    /**
     * List patients with search & pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $query = Patient::query()
            ->withCount([
                'appointments as total_appointments',
                'appointments as upcoming_appointments_count' => function ($q) {
                    $q->whereDate('appointment_date', '>=', today())
                        ->whereIn('status', [
                            AppointmentStatus::PendingConfirmation->value,
                            AppointmentStatus::Confirmed->value,
                        ]);
                },
            ]);

        /** @var User|null $user */
        $user = $request->user();

        // When accessed by a physiotherapist, restrict patient database exclusively to patients referred to physiotherapy
        if ($user && $user->isPhysiotherapist()) {
            $query->whereHas('physiotherapyReferrals');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%")
                    ->orWhere('file_number', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $patients = $query->latest('id')->paginate(50);

        return response()->json([
            'data' => $patients->items(),
            'meta' => [
                'current_page' => $patients->currentPage(),
                'last_page' => $patients->lastPage(),
                'per_page' => $patients->perPage(),
                'total' => $patients->total(),
            ],
        ]);
    }

    /**
     * Get single patient details including upcoming and completed appointments.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        /** @var Patient $patient */
        $patient = Patient::findOrFail($id);

        /** @var User|null $user */
        $user = $request->user();

        if ($user && $user->isPhysiotherapist() && ! $patient->physiotherapyReferrals()->exists()) {
            return response()->json([
                'message' => 'Unauthorized. Only patients referred to physiotherapy can be accessed.',
            ], 403);
        }

        // Fetch upcoming appointments
        $upcomingAppointments = Appointment::with([
            'doctor:id,name,specialization_id',
            'doctor.specialization:id,name',
            'assignedPhysiotherapist:id,name',
        ])
            ->where('patient_id', $patient->id)
            ->whereDate('appointment_date', '>=', today())
            ->whereIn('status', [
                AppointmentStatus::PendingConfirmation->value,
                AppointmentStatus::Confirmed->value,
            ])
            ->orderBy('appointment_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->get()
            ->map(fn (Appointment $apt) => [
                'id' => $apt->id,
                'reference' => $apt->reference,
                'doctor_id' => $apt->doctor_id,
                'doctor_name' => $apt->doctor?->name ?? 'Doctor',
                'doctor_specialization' => $apt->doctor?->specialization?->name,
                'appointment_type' => $apt->appointment_type?->value ?? $apt->appointment_type,
                'appointment_type_label' => $apt->appointment_type?->label() ?? 'Appointment',
                'appointment_date' => $apt->appointment_date?->format('Y-m-d') ?? (string) $apt->appointment_date,
                'start_time' => $apt->start_time,
                'end_time' => $apt->end_time,
                'status' => $apt->status?->value ?? (string) $apt->status,
                'status_label' => $apt->status?->label() ?? 'Pending',
                'internal_notes' => $apt->internal_notes,
                'appointment_notes' => $apt->internal_notes,
            ]);

        // Fetch completed appointments
        $completedAppointments = Appointment::with([
            'doctor:id,name,specialization_id',
            'doctor.specialization:id,name',
            'assignedPhysiotherapist:id,name',
            'consultation',
        ])
            ->where('patient_id', $patient->id)
            ->where(function ($q) {
                $q->where('status', AppointmentStatus::Completed->value)
                    ->orWhere(function ($pastQ) {
                        $pastQ->whereDate('appointment_date', '<', today())
                            ->whereNotIn('status', [
                                AppointmentStatus::Cancelled->value,
                                AppointmentStatus::Rejected->value,
                            ]);
                    });
            })
            ->orderBy('appointment_date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get()
            ->map(fn (Appointment $apt) => [
                'id' => $apt->id,
                'reference' => $apt->reference,
                'doctor_id' => $apt->doctor_id,
                'doctor_name' => $apt->doctor?->name ?? 'Doctor',
                'doctor_specialization' => $apt->doctor?->specialization?->name,
                'appointment_type' => $apt->appointment_type?->value ?? $apt->appointment_type,
                'appointment_type_label' => $apt->appointment_type?->label() ?? 'Appointment',
                'appointment_date' => $apt->appointment_date?->format('Y-m-d') ?? (string) $apt->appointment_date,
                'start_time' => $apt->start_time,
                'end_time' => $apt->end_time,
                'status' => $apt->status?->value ?? (string) $apt->status,
                'status_label' => $apt->status?->label() ?? 'Completed',
                'appointment_notes' => $apt->internal_notes,
                'internal_notes' => $apt->internal_notes,
                'doctor_remarks' => $apt->consultation?->remarks,
                'notes' => $apt->consultation?->remarks ?? $apt->internal_notes ?? 'Consultation conducted.',
                'physio_completion_notes' => $apt->physio_completion_notes,
                'completed_at' => $apt->completed_at?->format('Y-m-d H:i') ?? null,
            ]);

        return response()->json([
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'mobile_number' => $patient->mobile_number,
                'alternate_contact_number' => $patient->alternate_contact_number,
                'email' => $patient->email,
                'file_number' => $patient->file_number,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
                'age' => $patient->age,
                'gender' => $patient->gender,
                'registration_date' => $patient->registration_date?->format('Y-m-d'),
                'notes' => $patient->notes,
                'created_at' => $patient->created_at?->format('Y-m-d'),
            ],
            'upcoming_appointments' => $upcomingAppointments,
            'completed_appointments' => $completedAppointments,
        ]);
    }

    /**
     * Update patient details.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        /** @var Patient $patient */
        $patient = Patient::findOrFail($id);

        /** @var User|null $user */
        $user = $request->user();

        if ($user && $user->isPhysiotherapist() && ! $patient->physiotherapyReferrals()->exists()) {
            return response()->json([
                'message' => 'Unauthorized. Only patients referred to physiotherapy can be updated.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'mobile_number' => ['required', 'string', new ValidPhoneNumber($request->input('country_code'))],
            'alternate_country_code' => ['nullable', 'string', Rule::in(PhoneNumber::supportedCodes())],
            'alternate_contact_number' => ['nullable', 'string', new ValidPhoneNumber($request->input('alternate_country_code'))],
            'email' => ['nullable', 'email', 'max:255'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'gender' => ['nullable', 'in:M,F,O'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated['mobile_number'] = PhoneNumber::normalize($validated['mobile_number'], $validated['country_code'] ?? null);
        $validated['alternate_contact_number'] = PhoneNumber::normalize($validated['alternate_contact_number'] ?? null, $validated['alternate_country_code'] ?? null);
        unset($validated['country_code'], $validated['alternate_country_code']);

        $patient = $this->patientService->update($patient, $validated);

        return response()->json([
            'message' => 'Patient updated successfully.',
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'mobile_number' => $patient->mobile_number,
                'alternate_contact_number' => $patient->alternate_contact_number,
                'email' => $patient->email,
                'file_number' => $patient->file_number,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
                'age' => $patient->age,
                'gender' => $patient->gender,
                'registration_date' => $patient->registration_date?->format('Y-m-d'),
                'notes' => $patient->notes,
            ],
        ]);
    }
}
