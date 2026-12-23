<?php

use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\AdminDoctorManagementController;
use App\Http\Controllers\Api\AdminPhysioController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClinicScheduleController;
use App\Http\Controllers\Api\DoctorConsultationController;
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\PhysioAdminController;
use App\Http\Controllers\Api\PhysioAppointmentController;
use App\Http\Controllers\Api\PhysiotherapistController;
use App\Http\Controllers\Api\PublicBookingController;
use App\Http\Controllers\Api\ReceptionistAppointmentController;
use App\Http\Controllers\Api\ReceptionistReferralController;
use App\Http\Middleware\EnsureAdminUser;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes (v1)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // 1. Public Patient Online Booking Routes (Guest / Rate-Limited)
    Route::prefix('public')->group(function () {
        Route::get('/doctors', [PublicBookingController::class, 'doctors']);
        Route::get('/doctors/{id}/slots', [PublicBookingController::class, 'slots']);
        Route::post('/verify-file-number', [PublicBookingController::class, 'verifyFileNumber'])->middleware('throttle:20,1');
        Route::post('/patients/lookup', [PublicBookingController::class, 'lookupPatient'])->middleware('throttle:20,1');
        Route::post('/bookings', [PublicBookingController::class, 'store'])->middleware('throttle:10,1');
    });

    // 2. Authentication Routes
    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::put('/password', [AuthController::class, 'changePassword']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    // 3. Authenticated Staff Endpoints
    Route::middleware('auth:sanctum')->group(function () {

        // Receptionist Module
        Route::prefix('receptionist')->middleware('role:admin,receptionist')->group(function () {
            Route::get('/doctors', [ReceptionistAppointmentController::class, 'doctors']);
            Route::get('/doctors/{id}/slots', [ReceptionistAppointmentController::class, 'doctorSlots']);
            Route::get('/appointments', [ReceptionistAppointmentController::class, 'index']);
            Route::post('/appointments', [ReceptionistAppointmentController::class, 'store']);
            Route::get('/appointments/{id}/payments', [ReceptionistAppointmentController::class, 'payments']);
            Route::get('/consultation-collections/today', [ReceptionistAppointmentController::class, 'todaysCollectionSummary']);
            Route::get('/consultation-ledger', [ReceptionistAppointmentController::class, 'consultationLedger']);
            Route::patch('/appointments/{id}/confirm', [ReceptionistAppointmentController::class, 'confirm']);
            Route::get('/appointments/{id}/check-in-eligibility', [ReceptionistAppointmentController::class, 'checkInEligibility']);
            Route::post('/appointments/{id}/check-in', [ReceptionistAppointmentController::class, 'checkIn']);
            Route::patch('/appointments/{id}/reject', [ReceptionistAppointmentController::class, 'reject']);
            Route::post('/appointments/{id}/cancel', [ReceptionistAppointmentController::class, 'cancel']);
            Route::post('/appointments/{id}/reschedule', [ReceptionistAppointmentController::class, 'reschedule']);
            Route::patch('/appointments/{id}/assign-physio', [ReceptionistAppointmentController::class, 'assignPhysiotherapist']);
            Route::get('/patients/search', [ReceptionistAppointmentController::class, 'searchPatients']);
            Route::post('/patients', [ReceptionistAppointmentController::class, 'registerPatient']);

            // Physiotherapy Referral & Ledger Actions from Receptionist
            Route::post('/referrals', [ReceptionistReferralController::class, 'store']);
            Route::get('/referrals', [ReceptionistReferralController::class, 'index']);
            Route::patch('/referrals/{id}/assign', [ReceptionistReferralController::class, 'assignPhysiotherapist']);
            Route::post('/referrals/{id}/billing-plan', [ReceptionistReferralController::class, 'configureBillingPlan']);
            Route::post('/referrals/{id}/refund', [ReceptionistReferralController::class, 'recordRefund']);
            Route::post('/referrals/{id}/credit', [ReceptionistReferralController::class, 'allocateCredit']);
            Route::get('/physiotherapists', [ReceptionistReferralController::class, 'physiotherapists']);
            Route::post('/physio/payments', [PhysiotherapistController::class, 'recordPayment']);
            Route::get('/physio/ledger', [PhysiotherapistController::class, 'ledger']);
            Route::get('/physio/ledger/export', [PhysiotherapistController::class, 'exportLedger']);

            // Physiotherapy Appointment Scheduling
            Route::get('/physio-appointments/slots', [PhysioAppointmentController::class, 'slots']);
            Route::get('/physio-appointments', [PhysioAppointmentController::class, 'index']);
            Route::post('/physio-appointments', [PhysioAppointmentController::class, 'store']);
            Route::post('/physio-appointments/{id}/check-in', [PhysioAppointmentController::class, 'checkIn']);
            Route::post('/physio-appointments/{id}/reschedule', [PhysioAppointmentController::class, 'reschedule']);
            Route::post('/physio-appointments/{id}/cancel', [PhysioAppointmentController::class, 'cancel']);
            Route::post('/physio-appointments/{id}/no-show', [PhysioAppointmentController::class, 'noShow']);
        });

        // Common Patients CRM Endpoints
        Route::prefix('patients')->middleware('role:admin,receptionist,doctor,physiotherapist')->group(function () {
            Route::get('/', [PatientController::class, 'index']);
            Route::get('/{id}', [PatientController::class, 'show']);
            Route::put('/{id}', [PatientController::class, 'update']);
        });

        // Physiotherapist Clinical Module
        Route::prefix('physiotherapist')->middleware('role:admin,receptionist,physiotherapist')->group(function () {
            Route::get('/dashboard', [PhysiotherapistController::class, 'dashboard']);
            Route::get('/appointments', [PhysioAppointmentController::class, 'index']);
            Route::post('/appointments/{id}/start-treatment', [PhysioAppointmentController::class, 'startTreatment']);
            Route::get('/referrals/{id}', [PhysiotherapistController::class, 'showReferral']);
            Route::post('/referrals/{id}/start-session', [PhysiotherapistController::class, 'startSession']);
            Route::post('/treatment-sessions/{sessionId}/complete', [PhysiotherapistController::class, 'completeTreatmentSession']);
            Route::post('/treatment-sessions/{sessionId}/cancel', [PhysiotherapistController::class, 'cancelTreatmentSession']);
            Route::post('/referrals/{id}/complete-treatment', [PhysiotherapistController::class, 'completeTreatment']);
            Route::post('/referrals/{id}/close', [PhysiotherapistController::class, 'closeReferral']);
            Route::post('/referrals/{id}/cancel', [PhysiotherapistController::class, 'cancelReferral']);
            Route::get('/reports', [PhysiotherapistController::class, 'reports']);

            // Legacy backward-compatibility endpoints
            Route::get('/queue', [PhysiotherapistController::class, 'queue']);
            Route::post('/sessions/{id}/complete', [PhysiotherapistController::class, 'completeSession']);
        });

        // Physiotherapy Financial Endpoints (Admin & Receptionist only)
        Route::prefix('physiotherapist')->middleware('role:admin,receptionist')->group(function () {
            Route::post('/referrals/{id}/billing-plan', [ReceptionistReferralController::class, 'configureBillingPlan']);
            Route::post('/payments', [PhysiotherapistController::class, 'recordPayment']);
            Route::get('/ledger', [PhysiotherapistController::class, 'ledger']);
        });

        // Physiotherapy Check-in & Session Start
        Route::prefix('physio-admin')->middleware('role:admin,receptionist,physiotherapist')->group(function () {
            Route::get('/queue', [PhysioAdminController::class, 'queue']);
            Route::post('/referrals/{referralId}/check-in', [PhysioAdminController::class, 'checkIn']);
            Route::post('/visits/{visitId}/start-session', [PhysioAdminController::class, 'startSession']);
        });

        // Doctor Consultation & Workspace Module
        Route::prefix('doctor')->middleware('role:doctor')->group(function () {
            Route::get('/queue', [DoctorConsultationController::class, 'queue']);
            Route::get('/appointments', [DoctorConsultationController::class, 'appointments']);
            Route::post('/appointments/{id}/start-consultation', [DoctorConsultationController::class, 'startConsultation']);
            Route::get('/appointments/{id}/consultation', [DoctorConsultationController::class, 'getConsultationDetails']);
            Route::post('/appointments/{id}/draft', [DoctorConsultationController::class, 'saveDraft']);
            Route::post('/appointments/{id}/complete-consultation', [DoctorConsultationController::class, 'completeConsultation']);
            Route::get('/patients', [DoctorConsultationController::class, 'patients']);
            Route::get('/patients/{id}', [DoctorConsultationController::class, 'patientProfile']);
            Route::get('/consultations', [DoctorConsultationController::class, 'consultationHistory']);
            Route::get('/consultations/{id}', [DoctorConsultationController::class, 'consultationDetail']);
            Route::get('/profile', [DoctorConsultationController::class, 'profile']);
            Route::put('/profile', [DoctorConsultationController::class, 'updateProfile']);
            Route::put('/password', [DoctorConsultationController::class, 'changePassword']);
            Route::get('/physiotherapists', [ReceptionistReferralController::class, 'physiotherapists']);
        });

        // Common Clinic Schedule Read-Only for Staff (Doctors, Physios, Receptionists, Admins)
        Route::post('/referrals/{id}/revise-cost', [ReceptionistReferralController::class, 'reviseCost'])
            ->middleware('role:admin,receptionist,doctor');
        Route::get('/clinic-schedule', [ClinicScheduleController::class, 'index'])
            ->middleware('role:admin,receptionist,doctor,physiotherapist');
        Route::get('/admin/clinic-schedule', [ClinicScheduleController::class, 'index'])
            ->middleware('role:admin,receptionist,doctor,physiotherapist');
        Route::get('/admin/dashboard-stats', [AdminDashboardController::class, 'stats'])
            ->middleware('role:admin,receptionist');

        // Administrator Management & Reports Module (Restricted to Admin Role Only)
        Route::prefix('admin')->middleware(EnsureAdminUser::class)->group(function () {
            Route::get('/reports/daily', [AdminDashboardController::class, 'dailyReport']);
            Route::get('/reports/export', [AdminDashboardController::class, 'exportCsv']);

            // Doctor & Schedule Management
            Route::get('/doctors', [AdminDoctorManagementController::class, 'index']);
            Route::post('/doctors', [AdminDoctorManagementController::class, 'store']);
            Route::patch('/doctors/{id}', [AdminDoctorManagementController::class, 'update']);
            Route::post('/doctors/{id}/reset-password', [AdminDoctorManagementController::class, 'resetPassword']);
            Route::put('/doctors/{id}/schedules', [AdminDoctorManagementController::class, 'updateSchedules']);
            Route::post('/doctors/{id}/exceptions', [AdminDoctorManagementController::class, 'addException']);
            Route::delete('/doctors/{id}/exceptions/{exceptionId}', [AdminDoctorManagementController::class, 'removeException']);

            // Clinic Schedule Alteration & Exclusions (Admin Only)
            Route::put('/clinic-schedule', [ClinicScheduleController::class, 'updateSchedule']);
            Route::post('/clinic-schedule/exclusions', [ClinicScheduleController::class, 'addExclusion']);
            Route::delete('/clinic-schedule/exclusions/{id}', [ClinicScheduleController::class, 'removeExclusion']);

            // Admin Physiotherapy Supervision & Financial Controls
            Route::post('/physio/ledger/{id}/reverse', [AdminPhysioController::class, 'reverseTransaction']);
            Route::get('/physio/referrals', [ReceptionistReferralController::class, 'index']);
            Route::get('/physio/ledger', [PhysiotherapistController::class, 'ledger']);
            Route::get('/physio/ledger/export', [PhysiotherapistController::class, 'exportLedger']);
            Route::get('/physio/reports', [PhysiotherapistController::class, 'reports']);
        });
    });
});
