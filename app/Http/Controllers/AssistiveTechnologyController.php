<?php

namespace App\Http\Controllers;

use App\Helpers\TranslationHelper;
use App\Helpers\UserHelper;
use App\Http\Resources\AssistiveTechnologyResource;
use App\Models\Appointment;
use App\Models\AssistiveTechnology;
use App\Models\Forwarder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AssistiveTechnologyController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function index(Request $request)
    {
        $query = AssistiveTechnology::query();
        $authUser = Auth::user();

        if ($request->has('patient_id')) {
            $query->where('patient_id', $request->input('patient_id'));
        }

        if ($request->has('filters')) {
            $filters = $request->input('filters');
            $query->where(function ($query) use ($filters) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'assistive_name') {
                        $query->where('assistive_technology_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'provision_date') {
                        $provisionDate = date_create_from_format('d/m/Y', $filterObj->value);
                        $query->whereDate($filterObj->columnName, date_format($provisionDate, config('settings.defaultTimestampFormat')));
                    } elseif ($filterObj->columnName === 'follow_up_date') {
                        $followUpDate = date_create_from_format('d/m/Y', $filterObj->value);
                        $query->whereDate($filterObj->columnName, date_format($followUpDate, config('settings.defaultTimestampFormat')));
                    } elseif ($filterObj->columnName === 'created_by' && $filterObj->value !== '') {
                        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-name', [
                                'name' => $filterObj->value,
                            ]);

                        if ($response->successful()) {
                            $query->whereIn('therapist_id', $response->json('data', []));
                        }
                    } else {
                        $query->where($filterObj->columnName, 'like', '%' .  $filterObj->value . '%');
                    }
                }
            });
        }

        if ($request->has('search_value')) {
            $query->whereIn('assistive_technology_id', $request->input('search_value'));
        }

        $assistiveTechnologies = $query->paginate($request->input('page_size'));

        $therapistIds = collect($assistiveTechnologies->items())
            ->pluck('therapist_id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        // Retrieve only the therapist records needed for the current paginated results
        $therapistUsersRes = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-ids', [
                'ids' => json_encode($therapistIds),
                'user_type' => $authUser->user_type,
            ]);

        if (!$therapistUsersRes->successful()) {
            return response()->json(['success' => false, 'message' => $therapistUsersRes->body()]);
        }

        $therapistUsers = collect($therapistUsersRes->json('data', []))->keyBy('id');

        $translations = TranslationHelper::getTranslations($authUser->language_id);

        $assistiveTechnologies->transform(function ($ass) use ($therapistUsers, $authUser, $translations) {
            $therapist = $therapistUsers->get($ass->therapist_id);
            $ass->created_by = $therapist
                ? UserHelper::getFullName($therapist['last_name'] ?? '', $therapist['first_name'] ?? '', $authUser->language_id, $translations)
                : null;

            return $ass;
        });

        return [
            'success' => true,
            'data' => AssistiveTechnologyResource::collection($assistiveTechnologies),
            'info' => [
                'current_page' => $assistiveTechnologies->currentPage(),
                'total_count' => $assistiveTechnologies->total(),
            ],
        ];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     */
    public function store(Request $request)
    {
        $provisionDate = str_replace('/', '-', $request->input('provisionDate'));
        $followUpDate = str_replace('/', '-', $request->input('followUpDate'));
        $appointment = null;
        $user = Auth::user();
        // The signed-in therapist, whatever therapist id the request carries.
        $therapistId = $user->therapist_user_id;
        $patientId = $request->input('patientId');

        if ($followUpDate) {
            $timeRange = Appointment::parseTimeRange($request->input('appointmentFrom'), $request->input('appointmentTo'));
            if (!$timeRange) {
                return ['success' => false, 'message' => 'error_message.appointment_invalid_time'];
            }

            [$appointmentFrom, $appointmentTo] = $timeRange;

            $appointment = Appointment::withOverlapLock($therapistId, $patientId, function () use ($request, $appointmentFrom, $appointmentTo, $therapistId, $patientId) {
                // Check if overlap with any appointment.
                if ($this->validateOverlap($appointmentFrom, $appointmentTo, $therapistId, $patientId)) {
                    return null;
                }

                return Appointment::create([
                    'patient_id' => $patientId,
                    'therapist_id' => $therapistId,
                    'therapist_status' => Appointment::STATUS_ACCEPTED,
                    'patient_status' => Appointment::STATUS_INVITED,
                    'start_date' => $appointmentFrom,
                    'end_date' => $appointmentTo,
                    'type' => $request->input('appointmentType'),
                ]);
            });

            if (!$appointment) {
                return ['success' => false, 'message' => 'error_message.appointment_overlap'];
            }
        }

        AssistiveTechnology::create([
            'assistive_technology_id' => $request->input('assistiveTechnologyId'),
            'patient_id' => $patientId,
            'therapist_id' => $therapistId,
            'appointment_id' => $appointment ? $appointment->id : null,
            'provision_date' => date('Y-m-d', strtotime($provisionDate)),
            'follow_up_date' => $followUpDate ? date('Y-m-d', strtotime($followUpDate)) : null,
        ]);

        return ['success' => true, 'message' => 'success_message.assistive_technology_add'];
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param integer $id
     *
     * @return array
     */
    public function update(Request $request, $id)
    {
        $provisionDate = str_replace('/', '-', $request->input('provisionDate'));
        $followUpDate = str_replace('/', '-', $request->input('followUpDate'));
        $user = Auth::user();

        $assistive = AssistiveTechnology::findOrFail($id);

        if ($user->therapist_user_id !== $assistive->therapist_id) {
            return ['success' => false, 'message' => 'error_message.appointment_owner'];
        }

        if ($followUpDate) {
            $timeRange = Appointment::parseTimeRange($request->input('appointmentFrom'), $request->input('appointmentTo'));
            if (!$timeRange) {
                return ['success' => false, 'message' => 'error_message.appointment_invalid_time'];
            }

            [$appointmentFrom, $appointmentTo] = $timeRange;
        }

        $appointment = $assistive->appointment_id ? Appointment::find($assistive->appointment_id) : null;

        // A cancelled follow-up appointment is kept as it is; a new one is created below instead.
        // Without a follow-up date no times are sent, so the appointment is left untouched.
        if ($followUpDate && $appointment && !$appointment->isCancelled()) {
            $overlap = Appointment::withOverlapLock($assistive->therapist_id, $assistive->patient_id, function () use ($request, $assistive, $appointment, $appointmentFrom, $appointmentTo) {
                // Check if overlap with any appointment.
                if ($this->validateOverlap($appointmentFrom, $appointmentTo, $assistive->therapist_id, $assistive->patient_id, $appointment->id)) {
                    return true;
                }

                $updateField = [
                    'start_date' => $appointmentFrom,
                    'end_date' => $appointmentTo,
                    'type' => $request->input('appointmentType'),
                ];

                // Update patient status if appointment date changed.
                if ($appointmentFrom != $appointment->start_date || $appointmentTo != $appointment->end_date) {
                    $updateField['patient_status'] = Appointment::STATUS_INVITED;
                }

                $appointment->update($updateField);

                return false;
            });

            if ($overlap) {
                return ['success' => false, 'message' => 'error_message.appointment_overlap'];
            }

            // Notify the patient only when the follow-up appointment actually changed.
            if ($appointment->wasChanged(['start_date', 'end_date', 'type'])) {
                try {
                    Appointment::notification($appointment, 'updated');
                } catch (\Exception $e) {
                    Log::error($e->getMessage());
                }
            }
        } elseif ($followUpDate) {
            // Follow-up appointment added while editing, or replacing a cancelled one.
            $appointment = Appointment::withOverlapLock($assistive->therapist_id, $assistive->patient_id, function () use ($request, $assistive, $appointmentFrom, $appointmentTo) {
                // Check if overlap with any appointment.
                if ($this->validateOverlap($appointmentFrom, $appointmentTo, $assistive->therapist_id, $assistive->patient_id)) {
                    return null;
                }

                return Appointment::create([
                    'patient_id' => $assistive->patient_id,
                    'therapist_id' => $assistive->therapist_id,
                    'therapist_status' => Appointment::STATUS_ACCEPTED,
                    'patient_status' => Appointment::STATUS_INVITED,
                    'start_date' => $appointmentFrom,
                    'end_date' => $appointmentTo,
                    'type' => $request->input('appointmentType'),
                ]);
            });

            if (!$appointment) {
                return ['success' => false, 'message' => 'error_message.appointment_overlap'];
            }

            $assistive->appointment_id = $appointment->id;
        }

        $assistive->update([
            'assistive_technology_id' => $request->input('assistiveTechnologyId'),
            'provision_date' => date('Y-m-d', strtotime($provisionDate)),
            'follow_up_date' => $followUpDate ? date('Y-m-d', strtotime($followUpDate)) : null,
        ]);

        return ['success' => true, 'message' => 'success_message.assistive_technology_update'];
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param integer $id
     * @return array
     */
    public function destroy($id)
    {
        $user = Auth::user();
        $assistive = AssistiveTechnology::findOrFail($id);

        if ($user->therapist_user_id !== $assistive->therapist_id) {
            return ['success' => false, 'message' => 'error_message.appointment_owner'];
        }

        // Load the follow-up appointment before it is deleted along with the assistive technology.
        $appointment = $assistive->appointment_id ? Appointment::find($assistive->appointment_id) : null;

        $assistive->delete();

        // Tell the patient their upcoming follow-up appointment no longer takes place.
        if ($appointment && !$appointment->isCancelled() && $appointment->end_date->isFuture()) {
            try {
                Appointment::notification($appointment, 'cancelled');
            } catch (\Exception $e) {
                Log::error($e->getMessage());
            }
        }

        return ['success' => true, 'message' => 'success_message.assistive_technology_delete'];
    }

    /**
     * @return mixed
     */
    public function getAssistiveTechnologyProvidedPatients()
    {
        return AssistiveTechnology::join('users', 'assistive_technologies.patient_id', 'users.id')
            ->withTrashed()
            ->get([
                'assistive_technologies.*',
                'users.identity',
                'users.clinic_id',
                'users.country_id',
                'users.phc_service_id',
                'users.therapist_id',
                'users.date_of_birth',
                'users.enabled',
                'users.gender',
                'users.id as patient_id'
            ]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return bool
     */
    public function getUsedAssistiveTechnology(Request $request)
    {
        $assistiveTechnologyId = $request->input('assistive_technology_id');
        $assistiveTechnology = AssistiveTechnology::where('assistive_technology_id', $assistiveTechnologyId)->count();

        return $assistiveTechnology > 0;
    }

    /**
     * @param \DateTimeInterface $startDate
     * @param \DateTimeInterface $endDate
     * @param integer $therapistId
     * @param integer $patientId
     * @param integer|null $appointmentId
     *
     * @return integer
     */
    private function validateOverlap($startDate, $endDate, $therapistId, $patientId, $appointmentId = null)
    {
        return Appointment::countOverlap($startDate, $endDate, $therapistId, $patientId, $appointmentId);
    }
}
