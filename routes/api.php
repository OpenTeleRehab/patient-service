<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\ApiUserAuthController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AssistiveTechnologyController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CallHistoryController;
use App\Http\Controllers\ChartController;
use App\Http\Controllers\DataCleanUpController;
use App\Http\Controllers\ExternalApiController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\ForwarderController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PatientController;
use App\Http\Controllers\PatientDataExportController;
use App\Http\Controllers\ReferralAssignmentController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\TreatmentPlanController;
use App\Http\Controllers\TherapistController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\AuditLogController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::group(['middleware' => ['auth:api', 'user', 'verify.data.access']], function () {
    Route::get('auth/logout', [AuthController::class, 'logout'])->middleware('role:mobile');
    Route::get('auth/compare-pin', [AuthController::class, 'comparePinCode'])->middleware('role:mobile');
    Route::post('auth/change-pin', [AuthController::class, 'changeNewPinCode'])->middleware('role:mobile');
    Route::post('auth/accept-term-condition', [AuthController::class, 'acceptTermCondition'])->middleware('role:mobile');
    Route::post('auth/accept-privacy-policy', [AuthController::class, 'acceptPrivacyPolicy'])->middleware('role:mobile');
    Route::post('auth/enable-kid-theme', [AuthController::class, 'enableKidTheme'])->middleware('role:mobile');
    Route::post('auth/create-firebase-token', [AuthController::class, 'createFirebaseToken'])->middleware('role:mobile');
    Route::delete('auth/delete-firebase-token', [AuthController::class, 'deleteFirebaseToken'])->middleware('role:internal');

    Route::get('chart/get-data-for-global-admin', [ChartController::class, 'getDataForGlobalAdmin']); // deprecated
    Route::get('chart/get-data-for-country-admin', [ChartController::class, 'getDataForCountryAdmin']); // deprecated
    Route::get('chart/get-data-for-clinic-admin', [ChartController::class, 'getDataForClinicAdmin']); // deprecated

    // Notifications
    Route::get('/push-notification', [NotificationController::class, 'pushNotification'])->middleware('role:internal,mobile');

    // Patients
    Route::get('patient/id/{patient_id}', [PatientController::class, 'getById'])->middleware('role:internal');
    Route::get('patient/list/by-ids', [PatientController::class, 'getByIds'])->middleware('role:internal');
    Route::get('patient/list/global', [PatientController::class, 'getPatientsForGlobalData'])->middleware('role:internal');
    Route::get('patient/list/by-therapist-id', [PatientController::class, 'getByTherapistId'])->middleware('role:internal');
    Route::get('patient/list/by-therapist-ids', [PatientController::class, 'getByTherapistIds'])->middleware('role:internal');
    Route::get('patient/list/by-phc-worker-ids', [PatientController::class, 'getByPhcWorkerIds'])->middleware('role:internal');
    Route::get('patient/therapist-ids/by-phc-worker-id/{id}', [PatientController::class, 'getTherapistIdsByPhcWorkerId'])->middleware('role:internal');
    Route::get('patient/phc-worker-ids/by-therapist-id/{id}', [PatientController::class, 'getPhcWorkerIdsByTherapistId'])->middleware('role:internal');
    Route::get('patient/list/for-therapist-remove', [PatientController::class, 'getPatientForTherapistRemove'])->middleware('role:internal');
    Route::get('patient/list/for-phc-worker-remove', [PatientController::class, 'getPatientOfRemovePhcWorker'])->middleware('role:internal');
    Route::get('patient/list/data-for-phone-service', [PatientController::class, 'getPatientDataForPhoneService']); // Deprecated from phone service
    Route::get('patient/transfer', [PatientController::class, 'transfer']); // not used
    Route::get('patient/profile', [PatientController::class, 'getProfile'])->middleware('role:mobile');
    Route::get('patient/profile/export', [PatientController::class, 'export'])->middleware('role:mobile');
    Route::post('patient/data-export', [PatientDataExportController::class, 'store'])->middleware('role:mobile');
    Route::get('patient/data-export/{id}', [PatientDataExportController::class, 'show'])->middleware('role:mobile');
    Route::get('patient/data-export/{id}/download', [PatientDataExportController::class, 'download'])->middleware('role:mobile');
    Route::get('patient/get-call-access-token', [PatientController::class, 'getCallAccessToken'])->middleware('role:mobile');
    Route::get('patient/count/by-phone-number', [PatientController::class, 'getPatientByPhone'])->middleware('role:internal');
    Route::get('patient/list/get-raw-data', [PatientController::class, 'getPatientRawData'])->middleware('role:internal');
    Route::post('patient/delete/by-clinic', [PatientController::class, 'deleteByClinicId'])->middleware('role:internal');
    Route::post('patient/delete/by-therapist', [PatientController::class, 'deleteByTherapistId'])->middleware('role:internal');
    Route::post('patient/delete/by-phc-worker', [PatientController::class, 'deleteByPhcWorkerId'])->middleware('role:internal');
    Route::post('patient/transfer-to-therapist/{user}', [PatientController::class, 'transferToTherapist'])->middleware('role:internal');
    Route::post('patient/deleteAccount/{patient_id}', [PatientController::class, 'deleteAccount'])->middleware('role:internal');
    Route::post('patient/delete-chat-room/by-id', [PatientController::class, 'deleteChatRoomById'])->middleware('role:internal');
    Route::post('patient/activateDeactivateAccount/{patient_id}', [PatientController::class, 'activateDeactivateAccount'])->middleware('role:internal');
    Route::delete('patient/profile/delete', [PatientController::class, 'delete'])->middleware('role:mobile');
    Route::get('patient', [PatientController::class, 'index'])->middleware('role:internal');
    Route::post('patient', [PatientController::class, 'store'])->middleware('role:internal');
    Route::put('patient/{patient_id}', [PatientController::class, 'update'])->middleware('role:internal,mobile');
    Route::get('patient/list-for-chatroom', [PatientController::class, 'listForChatroom'])->middleware('role:internal');
    Route::get('patient/list-for-phc-worker', [PatientController::class, 'getPhcWorkerPatients'])->middleware('role:internal');

    // Data clean up across service
    Route::get('data-clean-up/users/count', [DataCleanUpController::class, 'countUsersByEntity'])->middleware('role:internal');
    Route::post('data-clean-up/users/delete', [DataCleanUpController::class, 'deleteUsersByEntity'])->middleware('role:internal');
    Route::post('data-clean-up/users/update', [DataCleanUpController::class, 'updateUsersByEntity'])->middleware('role:internal');

    // Activities
    Route::get('patient-activities/list/by-filters', [ActivityController::class, 'getActivities'])->middleware('role:internal');
    Route::get('patient-activities/list/by-ids', [ActivityController::class, 'getByIds'])->middleware('role:internal');
    Route::post('patient-activities/delete/by-ids', [ActivityController::class, 'deleteByIds']); // not used

    // Therapist
    Route::get('therapists', [TherapistController::class, 'getOwnTherapists'])->middleware('role:mobile');
    Route::get('phc-workers', [TherapistController::class, 'getOwnPhcWorkers'])->middleware('role:mobile');

    // Treatment Plans
    Route::post('treatment-plan/complete_activity', [TreatmentPlanController::class, 'completeActivity'])->middleware('role:mobile');
    Route::get('treatment-plan/get-summary', [TreatmentPlanController::class, 'getSummary'])->middleware('role:mobile');
    Route::get('treatment-plan/get-treatment-plan', [TreatmentPlanController::class, 'getActivities'])->middleware('role:mobile');
    Route::post('treatment-plan/complete_questionnaire', [TreatmentPlanController::class, 'completeQuestionnaire'])->middleware('role:mobile');
    Route::post('treatment-plan/complete_goal', [TreatmentPlanController::class, 'completeGoal'])->middleware('role:mobile');
    Route::get('treatment-plan/export/{treatment_plan_id}', [TreatmentPlanController::class, 'export'])->middleware('role:internal');
    Route::get('treatment-plan/get-used-disease', [TreatmentPlanController::class, 'getUsedDisease'])->middleware('role:internal');
    Route::get('treatment-plan/get-used-health-condition', [TreatmentPlanController::class, 'getUsedHealthCondition'])->middleware('role:internal');
    Route::get('treatment-plan/list/global', [TreatmentPlanController::class, 'getTreatmentPlanForGlobalData'])->middleware('role:internal');

    Route::get('patient-treatment-plan/get-treatment-plan-detail', [TreatmentPlanController::class, 'getActivities'])->middleware('role:internal');
    Route::apiResource('patient-treatment-plan', TreatmentPlanController::class)->parameters(['patient-treatment-plan' => 'treatment_plan_id'])->middleware('role:internal');

    // Appointments
    Route::get('appointment/get-patient-appointments', [AppointmentController::class, 'getPatientAppointments'])->middleware('role:mobile');
    Route::post('appointment/request-appointment', [AppointmentController::class, 'requestAppointment'])->middleware('role:mobile');
    Route::post('appointment/update-patient-status/{appointment}', [AppointmentController::class, 'updatePatientStatus'])->middleware('role:mobile');
    Route::post('appointment/updateStatus/{appointment_id}', [AppointmentController::class, 'updateStatus'])->middleware('role:internal');
    Route::put('appointment/update-as-read', [AppointmentController::class, 'updateAsRead'])->middleware('role:internal');
    Route::get('appointment', [AppointmentController::class, 'index'])->middleware('role:internal');
    Route::post('appointment', [AppointmentController::class, 'store'])->middleware('role:internal');
    Route::put('appointment/{appointment_id}', [AppointmentController::class, 'update'])->middleware('role:internal,mobile');
    Route::delete('appointment/{appointment_id}', [AppointmentController::class, 'destroy'])->middleware('role:internal,mobile');
    Route::get('appointment/count/overlap', [AppointmentController::class, 'countOverlapAppointment'])->middleware('role:internal');

    Route::get('treatment-plan/on-going/export', [TreatmentPlanController::class, 'exportOnGoing'])->middleware('role:mobile');
    Route::get('achievement/get-patient-achievements', [PatientController::class, 'getPatientAchievements'])->middleware('role:mobile');

    // Assistive technology
    Route::apiResource('patient-assistive-technologies', AssistiveTechnologyController::class)->parameters(['patient-assistive-technologies' => 'assistive_technology_id'])->middleware('role:internal');
    Route::get('assistive-technologies/get-at-patient', [AssistiveTechnologyController::class, 'getAssistiveTechnologyProvidedPatients'])->middleware('role:internal');
    Route::get('assistive-technologies/get-used-at', [AssistiveTechnologyController::class, 'getUsedAssistiveTechnology'])->middleware('role:internal');

    // Admin Service
    Route::name('admin.')->group(function () {
        Route::get('profession', [ForwarderController::class, 'index'])->middleware('role:mobile');
        Route::post('survey/skip', [ForwarderController::class, 'store'])->middleware('role:mobile');
        Route::post('survey/submit', [ForwarderController::class, 'store'])->middleware('role:mobile');
        Route::get('survey/list/publish-survey', [ForwarderController::class, 'index'])->middleware('role:mobile');
    });

    // Report
    Route::get('export', [ReportController::class, 'export'])->middleware('role:internal');

    // Call history
    Route::apiResource('call-history', CallHistoryController::class)->middleware('role:internal');

    Route::get('download-file', [FileController::class, 'download'])->middleware('role:internal');

    // Referral
    Route::get('patient-referrals/count', [ReferralController::class, 'countReferrals'])->middleware('role:internal');
    Route::put('patient-referrals/{id}/decline', [ReferralController::class, 'decline'])->middleware('role:internal');
    Route::apiResource('patient-referrals', ReferralController::class)->middleware('role:internal');

    // Referral assignment
    Route::get('patient-referral-assignments/count', [ReferralAssignmentController::class, 'countReferralAssignments'])->middleware('role:internal');
    Route::put('patient-referral-assignments/{id}/accept', [ReferralAssignmentController::class, 'accept'])->middleware('role:internal');
    Route::put('patient-referral-assignments/{id}/decline', [ReferralAssignmentController::class, 'decline'])->middleware('role:internal');
    Route::put('patient-referral-assignments/{patientId}/counter-referral', [ReferralAssignmentController::class, 'counterReferral'])->middleware('role:internal');
    Route::apiResource('patient-referral-assignments', ReferralAssignmentController::class)->middleware('role:internal');

    // Audit log
    Route::get('patient-audit-logs', [AuditLogController::class, 'index'])->middleware('role:internal');
});

// Public
Route::post('register/send-code', [RegistrationController::class, 'sendCode']);
Route::post('register/verify-code', [RegistrationController::class, 'verifyCode']);

// App Setting
Route::get('app/settings', [SettingController::class, 'getSetting']);

Route::post('auth/login', [AuthController::class, 'login']);
Route::post('auth/add-new-pin', [AuthController::class, 'addNewPinCode']);

Route::get('achievement/get-badge-icon/{filename}', [PatientController::class, 'getBadgeIcon']);

Route::get('therapist/by-ids', [TherapistController::class, 'getByIds']); // @deprecated

Route::get('phc-worker/by-ids', [TherapistController::class, 'getPhcWorkerByIds']);

Route::name('admin.')->group(function () {
    Route::get('country/list/by-clinic', [ForwarderController::class, 'index']);
});

Route::post('/external/login', [ApiUserAuthController::class, 'login']);
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/external/logout', [ApiUserAuthController::class, 'logout']);
    Route::get('/external/patients', [ExternalApiController::class, 'getPatients']);
    Route::get('/external/patient/{id}', [ExternalApiController::class, 'getPatient']);
});
