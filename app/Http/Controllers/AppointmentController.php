<?php

namespace App\Http\Controllers;

use App\Helpers\TranslationHelper;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class AppointmentController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/appointment',
        tags: ['Appointment'],
        summary: 'Appointment list',
        operationId: 'appointmentList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'date',
                in: 'query',
                description: 'Date',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date'),
            ),
            new OA\Parameter(
                name: 'now',
                in: 'query',
                description: 'Now',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index(Request $request)
    {
        $date = date_create_from_format(config('settings.date_format'), $request->input('date'));
        $now = $request->input('now');
        $authUser = Auth::user();
        $therapistId = $authUser->therapist_user_id;

        $calendarData = Appointment::where('therapist_id', $therapistId)
            ->whereYear('start_date', $date->format('Y'))
            ->whereMonth('start_date', $date->format('m'))
            ->where('therapist_status', '!=', Appointment::STATUS_CANCELLED)
            ->where('patient_status', '!=', Appointment::STATUS_CANCELLED)
            ->get();

        $appointments = Appointment::where('therapist_id', $therapistId)
            ->whereNotIn('therapist_status', [Appointment::STATUS_CANCELLED, Appointment::STATUS_INVITED])
            ->where('patient_status', '!=', Appointment::STATUS_CANCELLED);


        $newAppointments = Appointment::where('therapist_id', $therapistId)
            ->where('created_by_therapist', 0)
            ->where('therapist_status', Appointment::STATUS_INVITED)
            ->where('patient_status', '!=', Appointment::STATUS_CANCELLED);

        // Count the number of unread patient actions for a therapist and the number of pending appointment requests from patients
        $upComingAppointments = Appointment::where(function ($query) use ($now, $therapistId) {
            $query->where('therapist_id', $therapistId)
                ->where('created_by_therapist', 0)
                ->where('end_date', '>=', $now)
                ->where('therapist_status', Appointment::STATUS_INVITED)
                ->where('patient_status', '!=', Appointment::STATUS_CANCELLED);
        })->orWhere(function ($query) use ($therapistId) {
            $query->where('therapist_id', $therapistId)
                ->whereIn('patient_status', [Appointment::STATUS_CANCELLED, Appointment::STATUS_REJECTED, Appointment::STATUS_ACCEPTED])
                ->where('unread', true);
        })->count();

        $unreadAppointments = Appointment::where('therapist_id', $therapistId)
            ->whereIn('patient_status', [Appointment::STATUS_CANCELLED, Appointment::STATUS_REJECTED, Appointment::STATUS_ACCEPTED])
            ->where('unread', true)
            ->get();

        if ($request->input('selected_from_date')) {
            $selectedFromDate = date_create_from_format('Y-m-d H:i:s', $request->input('selected_from_date'));
            $selectedToDate = date_create_from_format('Y-m-d H:i:s', $request->input('selected_to_date'));

            $appointments->where('start_date', '>=', $selectedFromDate)
                ->where('start_date', '<=', $selectedToDate);

            $newAppointments->where('start_date', '>=', $selectedFromDate)
            ->where('start_date', '<=', $selectedToDate);
        } else {
            $appointments->where('end_date', '>', $now);
            $newAppointments->where('end_date', '>', $now);
        }

        if ($request->input('patient_id')) {
            $appointments->where('patient_id', $request->input('patient_id'));
        }

        $data = [
            'upcomingAppointments' => $upComingAppointments,
            'calendarData' => $calendarData,
            'approves' => AppointmentResource::collection($appointments->orderBy('start_date')->get()),
            'newAppointments' => AppointmentResource::collection($newAppointments->orderBy('start_date')->get()),
            'unreadAppointments' => AppointmentResource::collection($unreadAppointments),
        ];
        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/appointment',
        tags: ['Appointment'],
        summary: 'Create appointment',
        operationId: 'createAppointment',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'from',
                in: 'query',
                description: 'From',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date-time(yyyy-mm-dd hh:mm:ss)'),
            ),
            new OA\Parameter(
                name: 'to',
                in: 'query',
                description: 'To',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date-time(yyyy-mm-dd hh:mm:ss)'),
            ),
            new OA\Parameter(
                name: 'patient_id',
                in: 'query',
                description: 'Patient id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function store(Request $request)
    {
        $timeRange = Appointment::parseTimeRange($request->input('from'), $request->input('to'));
        if (!$timeRange) {
            return ['success' => false, 'message' => 'error_message.appointment_invalid_time'];
        }

        [$startDate, $endDate] = $timeRange;
        $therapistId = Auth::user()->therapist_user_id;
        $patientId = $request->input('patient_id');

        return Appointment::withOverlapLock($therapistId, $patientId, function () use ($request, $startDate, $endDate, $therapistId, $patientId) {
            // Check if overlap with any appointment.
            if ($this->validateOverlap($startDate, $endDate, $therapistId, $patientId)) {
                return ['success' => false, 'message' => 'error_message.appointment_overlap'];
            }

            Appointment::create([
                'therapist_id' => $therapistId,
                'patient_id' => $patientId,
                'therapist_status' => Appointment::STATUS_ACCEPTED,
                'patient_status' => Appointment::STATUS_INVITED,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'note' => $request->input('note'),
                'type' => $request->input('type'),
            ]);

            return ['success' => true, 'message' => 'success_message.appointment_add'];
        });
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Appointment $appointment
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/appointment/{id}',
        tags: ['Appointment'],
        summary: 'Update appointment',
        operationId: 'updateAppointment',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'from',
                in: 'query',
                description: 'From',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date-time(yyyy-mm-dd hh:mm:ss)'),
            ),
            new OA\Parameter(
                name: 'to',
                in: 'query',
                description: 'To',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date-time(yyyy-mm-dd hh:mm:ss)'),
            ),
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function update(Request $request, $id)
    {
        $appointment = Appointment::findOrFail($id);

        $timeRange = Appointment::parseTimeRange($request->input('from'), $request->input('to'));
        if (!$timeRange) {
            return ['success' => false, 'message' => 'error_message.appointment_invalid_time'];
        }

        [$startDate, $endDate] = $timeRange;

        $overlap = Appointment::withOverlapLock($appointment->therapist_id, $appointment->patient_id, function () use ($request, $appointment, $startDate, $endDate) {
            // Check if overlap with any appointment.
            if ($this->validateOverlap($startDate, $endDate, $appointment->therapist_id, $appointment->patient_id, $appointment->id)) {
                return true;
            }

            $updateFile = [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'note' => $request->input('note'),
                'type' => $request->input('type'),
            ];

            // Update patient status if appointment data changed.
            if ($startDate != $appointment->start_date || $endDate != $appointment->end_date) {
                $updateFile['patient_status'] = Appointment::STATUS_INVITED;
            }
            $appointment->update($updateFile);

            return false;
        });

        if ($overlap) {
            return ['success' => false, 'message' => 'error_message.appointment_overlap'];
        }

        try {
            Appointment::notification($appointment, 'updated');
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.appointment_update'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getPatientAppointments(Request $request)
    {
        $appointments = Appointment::where('patient_id', Auth::id())
            ->where('end_date', '>=', $request->input('now'))
            ->where('therapist_status', '!=', Appointment::STATUS_CANCELLED)
            ->where('patient_status', '!=', Appointment::STATUS_CANCELLED)
            ->orderBy('start_date')
            ->paginate($request->input('page_size'));

        $info = [
            'current_page' => $appointments->currentPage(),
            'last_page' => $appointments->lastPage(),
            'total_count' => $appointments->total(),
        ];

        $data = AppointmentResource::collection($appointments);
        return ['success' => true, 'data' => $data, 'info' => $info];
    }

    /**
     * @param \DateTimeInterface $startDate
     * @param \DateTimeInterface $endDate
     * @param integer $therapistId
     * @param integer $patientId
     * @param integer|null $appointmentId
     *
     * @return integer
     *
     * @throws \App\Exceptions\AppointmentOverlapCheckException When the therapist service cannot tell.
     */
    private function validateOverlap($startDate, $endDate, $therapistId, $patientId, $appointmentId = null)
    {
        return Appointment::countOverlap($startDate, $endDate, $therapistId, $patientId, $appointmentId);
    }

    /**
     * @param Request $request
     * @param \App\Models\Appointment $appointment
     * @return array
     */
    public function updateStatus(Request $request, $id)
    {
        $appointment = Appointment::findOrFail($id);
        $appointment->update([
            'therapist_status' => $request->input('therapist_status')
        ]);

        try {
            Appointment::notification($appointment, $request->input('therapist_status'));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        return [
            'success' => true,
            'message' => 'success_message.appointment_update',
            'data' => new AppointmentResource($appointment)
        ];
    }

    /**
     * @param \App\Models\Appointment $appointment
     *
     *  @param \Illuminate\Http\Request $request
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/appointment/{id}',
        tags: ['Appointment'],
        summary: 'Delete appointment',
        operationId: 'deleteAppointment',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function destroy($id)
    {
        $appointment = Appointment::findOrFail($id);
        if ($appointment->created_by_therapist) {
            $appointment->update(['therapist_status' => Appointment::STATUS_CANCELLED]);
        } else {
            $appointment->update([
                'patient_status' => Appointment::STATUS_CANCELLED,
                'unread' => true,
            ]);
        }

        try {
            Appointment::notification($appointment, 'cancelled');
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.appointment_cancel'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function requestAppointment(Request $request)
    {
        $timeRange = Appointment::parseTimeRange($request->input('start_date'), $request->input('end_date'));
        if (!$timeRange) {
            return ['success' => false, 'message' => 'error_message.appointment_invalid_time'];
        }

        [$startDate, $endDate] = $timeRange;
        $patientId = Auth::id();

        if ($request->input('id') !== null) {
            // Only the patient's own appointment, with the therapist or PHC worker it already has.
            $appointment = Appointment::where('patient_id', $patientId)->findOrFail($request->input('id'));
            $therapistId = $appointment->therapist_id;
        } else {
            $appointment = null;
            $therapistId = $request->input('therapist_id');

            if (!filter_var($therapistId, FILTER_VALIDATE_INT)) {
                return ['success' => false, 'message' => 'error.message.therapist'];
            }
        }

        $fields = [
            'patient_status' => Appointment::STATUS_ACCEPTED,
            'therapist_status' => Appointment::STATUS_INVITED,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'created_by_therapist' => false,
            'type' => $request->input('type'),
        ];

        $overlap = Appointment::withOverlapLock($therapistId, $patientId, function () use ($appointment, $fields, $startDate, $endDate, $therapistId, $patientId) {
            // Check if overlap with any appointment.
            if ($this->validateOverlap($startDate, $endDate, $therapistId, $patientId, $appointment?->id)) {
                return true;
            }

            if ($appointment) {
                $appointment->update($fields);
            } else {
                Appointment::create($fields + ['patient_id' => $patientId, 'therapist_id' => $therapistId]);
            }

            return false;
        });

        if ($overlap) {
            return ['success' => false, 'message' => 'error_message.appointment_overlap'];
        }

        try {
            if ($appointment) {
                Appointment::notification($appointment, 'updated');
            }
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        return ['success' => true];
    }

    /**
     * @param Request $request
     * @param \App\Models\Appointment $appointment
     * @return array
     */
    public function updatePatientStatus(Request $request, Appointment $appointment)
    {
        $status = $request->input('status');
        $arr = ['patient_status' => $status];

        if (in_array($status, [Appointment::STATUS_ACCEPTED, Appointment::STATUS_REJECTED])) {
            $arr['unread'] = true;
        }

        $appointment->update($arr);

        try {
            Appointment::notification($appointment, $status);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
        }

        $message = 'success_message.appointment_update';
        return ['success' => true, 'message' => $message, 'data' => new AppointmentResource($appointment)];
    }

    /**
     * Undocumented function
     *
     * @param Request $request
     * @return void
     */
    public function updateAsRead(Request $request)
    {
        Appointment::whereIn('id', $request)->update(['unread' => false]);

        return ['success' => true, 'message' => 'success_message.unread_update'];
    }

    /**
     * Count overlap appointments for therapist or phc worker
     *
     * @param Request $request
     * @return array
     */
    public function countOverlapAppointment(Request $request)
    {
        $requesterId = $request->input('requester_id');
        $recipientId = $request->input('recipient_id');
        $startDate = date_create_from_format('Y-m-d H:i:s', $request->input('start_date'));
        $endDate = date_create_from_format('Y-m-d H:i:s', $request->input('end_date'));

        $overlap = Appointment::active()->whereIn('therapist_id', [$requesterId, $recipientId])
            ->where('start_date', '<', $endDate)->where('end_date', '>', $startDate);

        return ['success' => true, 'data' => $overlap->count()];
    }
}
