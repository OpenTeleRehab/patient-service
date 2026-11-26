<?php

namespace App\Http\Controllers;

use App\Events\PodcastCalculatorEvent;
use App\Events\TreatmentPlanEvent;
use App\Exports\TreatmentPlanExport;
use App\Helpers\TranslationHelper;
use App\Helpers\TreatmentActivityHelper;
use App\Helpers\UserHelper;
use App\Http\Resources\GoalResource;
use App\Http\Resources\TreatmentPlanResource;
use App\Models\Activity;
use App\Models\Forwarder;
use App\Models\Goal;
use App\Models\QuestionnaireAnswer;
use App\Models\TreatmentPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class TreatmentPlanController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/treatment-plan',
        tags: ['Treatment plan'],
        summary: 'Treatment plan list',
        operationId: 'treatmentPlanList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'page_size',
                in: 'query',
                description: 'Limit',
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
    public function index(Request $request)
    {
        $data = $request->all();
        $authUser = Auth::user();

        $query = TreatmentPlan::query();

        $patientQuery = User::query();
        if (isset($data['country_id'])) {
            $patientQuery->where('country_id', $data['country_id']);
        }
        if (isset($data['clinic_id'])) {
            $patientQuery->where('clinic_id', $data['clinic_id']);
        }
        if (isset($data['therapist_id'])) {
            $therapistId = intval($data['therapist_id']);
            $patientQuery->where(function ($q) use ($therapistId) {
                $q->where('therapist_id', $therapistId)
                    ->orWhereJsonContains('secondary_therapists', $therapistId);
            });
        }
        $patientIds = $patientQuery->exists() ? $patientQuery->pluck('id') : null;
        if ($patientIds) {
            $query = TreatmentPlan::whereIn('patient_id', $patientIds);
        }

        if (isset($data['treatment_plan_id'])) {
            $query = TreatmentPlan::where('id', $data['treatment_plan_id']);
        }

        if (isset($data['patient_id'])) {
            $query = TreatmentPlan::where('patient_id', $data['patient_id']);
        }

        if (isset($data['search_value']) && $data['search_value'] !== '') {
            $query->where(function ($query) use ($data) {
                $query->where('name', 'like', '%' . $data['search_value'] . '%');
            });
        }

        if (isset($data['filters'])) {
            $filters = $request->input('filters');
            $query->where(function ($query) use ($filters) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'treatment_status') {
                        $status = $filterObj->value;
                        switch ($status) {
                            case TreatmentPlan::FILTER_STATUS_PLANNED:
                                $query->whereDate('start_date', '>', Carbon::now());
                                break;
                            case TreatmentPlan::FILTER_STATUS_FINISHED:
                                $query->whereDate('end_date', '<', Carbon::now());
                                break;
                            case TreatmentPlan::FILTER_STATUS_ON_GOING:
                                $query->whereDate('start_date', '<=', Carbon::now());
                                $query->whereDate('end_date', '>=', Carbon::now());
                        }
                    } elseif ($filterObj->columnName === 'start_date' || $filterObj->columnName === 'end_date') {
                        $dates = explode(' - ', $filterObj->value);
                        $startDate = date_create_from_format('d/m/Y', $dates[0]);
                        $endDate = date_create_from_format('d/m/Y', $dates[1]);
                        $startDate->format('Y-m-d');
                        $endDate->format('Y-m-d');
                        $query->whereDate($filterObj->columnName, '>=', $startDate)
                            ->whereDate($filterObj->columnName, '<=', $endDate);
                    } elseif ($filterObj->columnName === 'creator_name' && $filterObj->value !== '') {
                        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-name', [
                                'name' => $filterObj->value,
                            ]);

                        if ($response->successful()) {
                            $query->whereIn('created_by', $response->json('data', []));
                        }
                    } else {
                        $query->where($filterObj->columnName, 'like', '%' . $filterObj->value . '%');
                    }
                }
            });
        }

        // Therapists and PHC workers may only list treatment plans of patients they are the lead or a supplementary therapist/PHC worker of.
        $authUserId = (int)($authUser->therapist_user_id ?? 0);
        if ($authUserId && $authUser->user_type === User::GROUP_THERAPIST) {
            $query->whereIn('patient_id', User::select('id')->where(function ($q) use ($authUserId) {
                $q->where('therapist_id', $authUserId)
                    ->orWhereJsonContains('secondary_therapists', $authUserId);
            }));
        } elseif ($authUserId && $authUser->user_type === User::GROUP_PHC_WORKER) {
            $query->whereIn('patient_id', User::select('id')->where(function ($q) use ($authUserId) {
                $q->where('phc_worker_id', $authUserId)
                    ->orWhereJsonContains('supplementary_phc_workers', $authUserId);
            }));
        }

        $treatmentPlans = $query->paginate($data['page_size']);

        $createdByIds = collect($treatmentPlans->items())
            ->pluck('created_by')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        // Retrieve only the therapist records needed for the current paginated results
        $therapistUsersRes = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-ids', [
                'ids' => json_encode($createdByIds),
                'user_type' => $authUser->user_type,
            ]);

        if (!$therapistUsersRes->successful()) {
            return response()->json(['success' => false, 'message' => $therapistUsersRes->body()]);
        }

        $therapistUsers = collect($therapistUsersRes->json('data', []))->keyBy('id');
        if ($therapistUsers->isNotEmpty()) {
            $translations = TranslationHelper::getTranslations($authUser->language_id);

            $treatmentPlans->transform(function ($treatmentPlan) use ($therapistUsers, $authUser, $translations) {
                $createdBy = $therapistUsers->get($treatmentPlan->created_by);
                $treatmentPlan->creator_name = UserHelper::getFullName(data_get($createdBy, 'last_name', ''), data_get($createdBy, 'first_name', ''), $authUser->language_id, $translations);

                return $treatmentPlan;
            });
        }

        $info = [
            'current_page' => $treatmentPlans->currentPage(),
            'total_count' => $treatmentPlans->total(),
        ];

        return ['success' => true, 'data' => TreatmentPlanResource::collection($treatmentPlans), 'info' => $info];
    }

    public function show($id)
    {
        $treatmentPlans = TreatmentPlan::where('id', $id)->get();
        return ['success' => true, 'data' => new TreatmentPlanResource($treatmentPlans)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    public function store(Request $request)
    {
        $name = $request->input('name');
        $description = $request->input('description');
        $patientId = $request->input('patient_id');
        $therapistId = $request->input('therapist_id');
        $healthConditionId = $request->input('health_condition_id');
        $healthConditionGroupId = $request->input('health_condition_group_id');

        $startDate = date_create_from_format(config('settings.date_format'), $request->input('start_date'))->format('Y-m-d');
        $endDate = date_create_from_format(config('settings.date_format'), $request->input('end_date'))->format('Y-m-d');

        // Check if there is any overlap schedule.
        $overlapRecords = TreatmentPlan::where('patient_id', $patientId)
            ->where(function ($query) use ($startDate, $endDate) {
                $query->whereBetween('start_date', [$startDate, $endDate])
                    ->orWhereBetween('end_date', [$startDate, $endDate])
                    ->orWhere('start_date', '<', $startDate)->where('end_date', '>', $startDate);
            })->get();

        if (count($overlapRecords)) {
            return ['success' => false, 'message' => 'error_message.treatment_plan_assign_to_patient_overlap_schedule'];
        }

        // Check if ongoing treatment over the limit.
        $overLimit = $this->validateOngoingTreatmentOverLimit($startDate, $endDate, $therapistId);
        if (!empty($overLimit)) {
            return $overLimit;
        }

        $treatmentPlan = TreatmentPlan::create([
            'name' => $name,
            'description' => $description,
            'patient_id' => $patientId,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'status' => TreatmentPlan::STATUS_PLANNED,
            'total_of_weeks' => $request->input('total_of_weeks', 1),
            'created_by' => $therapistId,
            'health_condition_id' => $healthConditionId,
            'health_condition_group_id' => $healthConditionGroupId,
        ]);

        if (!$treatmentPlan) {
            return ['success' => false, 'message' => 'error_message.treatment_plan_assign_to_patient'];
        }

        $this->updateOrCreateGoals($treatmentPlan->id, $request->input('goals', []));
        $this->updateOrCreateActivities($treatmentPlan->id, $request->input('activities', []), $therapistId);
        $this->notifyPatient($treatmentPlan, TreatmentPlanEvent::ACTION_CREATED);

        return ['success' => true, 'message' => 'success_message.treatment_plan_assign_to_patient', 'data' => $treatmentPlan];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param int $id
     *
     * @return array
     */
    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $patientId = $request->input('patient_id');
        $description = $request->input('description');
        $therapistId = $request->input('therapist_id');
        $startDate = date_create_from_format(config('settings.date_format'), $request->input('start_date'))->format('Y-m-d');
        $endDate = date_create_from_format(config('settings.date_format'), $request->input('end_date'))->format('Y-m-d');
        $healthConditionId = $request->input('health_condition_id');
        $healthConditionGroupId = $request->input('health_condition_group_id');

        // Check if there is any overlap schedule.
        $overlapRecords = TreatmentPlan::where('patient_id', $patientId)
            ->where('id', '<>', $id)
            ->where(function ($query) use ($startDate, $endDate) {
                $query->whereBetween('start_date', [$startDate, $endDate])
                    ->orWhereBetween('end_date', [$startDate, $endDate]);
            })->get();

        if (count($overlapRecords)) {
            return ['success' => false, 'message' => 'error_message.treatment_plan_assign_to_patient_overlap_schedule'];
        }

        // Check if ongoing treatment over the limit.
        $overLimit = $this->validateOngoingTreatmentOverLimit($startDate, $endDate, $therapistId, $id);

        if (!empty($overLimit)) {
            return $overLimit;
        }

        $treatmentPlan = TreatmentPlan::find($id);
        $previousEndDate = $treatmentPlan->end_date;
        $treatmentPlan->update([
            'name' => $request->input('name'),
            'description' => $description,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'total_of_weeks' => $request->input('total_of_weeks', 1),
            'health_condition_id' => $healthConditionId,
            'health_condition_group_id' => $healthConditionGroupId,
        ]);

        $this->updateOrCreateActivities($id, $request->input('activities', []), $therapistId);
        $this->updateOrCreateGoals($id, $request->input('goals', []));
        $this->notifyPatient($treatmentPlan, TreatmentPlanEvent::ACTION_UPDATED, $previousEndDate);

        return ['success' => true, 'message' => 'success_message.treatment_plan_update'];
    }

    /**
     * Push the change to the patient's app, so it fetches the latest treatment plan without waiting to be reopened.
     *
     * @param \App\Models\TreatmentPlan $treatmentPlan
     * @param string $action
     * @param \Carbon\Carbon|null $previousEndDate
     *
     * @return void
     */
    private function notifyPatient(TreatmentPlan $treatmentPlan, string $action, $previousEndDate = null)
    {
        $patient = User::find($treatmentPlan->patient_id);

        // The app only shows the ongoing treatment plan, so a change to a finished one has nothing to refresh.
        // Ending an ongoing plan early still does: the app has to drop it.
        $endDate = $previousEndDate && $previousEndDate->gt($treatmentPlan->end_date) ? $previousEndDate : $treatmentPlan->end_date;
        if (!$patient || $patient->devices->isEmpty() || $endDate->copy()->endOfDay()->isPast()) {
            return;
        }

        try {
            $translations = TranslationHelper::getTranslations($patient->language_id);
        } catch (\Exception $e) {
            // Translation service down: still notify, in English.
            Log::warning('Treatment plan notification translations failed', ['error' => $e->getMessage()]);
            $translations = [];
        }

        $defaults = [
            TreatmentPlanEvent::ACTION_CREATED => 'New treatment plan',
            TreatmentPlanEvent::ACTION_UPDATED => 'Treatment plan updated',
        ];
        $title = $translations['treatment_plan.notification.' . $action] ?? $defaults[$action];
        $body = $translations['treatment_plan.notification.body'] ?? 'Open the app to see your latest activities.';

        foreach ($patient->devices as $device) {
            event(new TreatmentPlanEvent($device->fcm_token, $title, $body, $treatmentPlan->id, $action));
        }
    }

    /**
     * @param int $treatmentPlanId
     * @param array $goals
     *
     * @return void
     */
    private function updateOrCreateGoals(int $treatmentPlanId, array $goals = [])
    {
        $goalIds = [];
        $user = Auth::user();
        foreach ($goals as $goal) {
            $goalObj = Goal::updateOrCreate(
                [
                    'id' => isset($goal['id']) ? $goal['id'] : null,
                ],
                [
                    'treatment_plan_id' => $treatmentPlanId,
                    'title' => $goal['title'],
                    'frequency' => $goal['frequency'],
                ]
            );
            $goalIds[] = $goalObj->id;
        }

        // Remove deleted goals.
        Goal::where('treatment_plan_id', $treatmentPlanId)
            ->whereNotIn('id', $goalIds)
            ->get()
            ->each(function ($goal) {
                $goal->delete();
            });;

        // Ratings of removed goals. A goal row's `activity_id` is its goal; comparing its own `id` deleted every
        // rating whenever the plan was saved.
        Activity::where('treatment_plan_id', $treatmentPlanId)
            ->where('type', Activity::ACTIVITY_TYPE_GOAL)
            ->whereNotIn('activity_id', $goalIds)
            ->get()
            ->each(function ($activity) {
                $activity->delete();
            });
    }

    /**
     * @param int $treatmentPlanId
     * @param array $activities
     * @param int $createdBy
     *
     * @return void
     */
    private function updateOrCreateActivities(int $treatmentPlanId, array $activities, $createdBy)
    {
        $activityIds = [];
        $user = Auth::user();
        foreach ($activities as $activity) {
            $customExercises = isset($activity['customExercises']) ? $activity['customExercises'] : [];
            $exercises = isset($activity['exercises']) ? $activity['exercises'] : [];
            $materials = isset($activity['materials']) ? $activity['materials'] : [];
            $questionnaires = isset($activity['questionnaires']) ? $activity['questionnaires'] : [];

            if (count($exercises) > 0) {
                foreach ($exercises as $exercise) {
                    $existedExercise = Activity::where('activity_id', $exercise)
                        ->where('type', Activity::ACTIVITY_TYPE_EXERCISE)
                        ->where('treatment_plan_id', $treatmentPlanId)
                        ->where('day', $activity['day'])
                        ->where('week', $activity['week'])
                        ->first();

                    $updateFields = [
                        'treatment_plan_id' => $treatmentPlanId,
                        'week' => $activity['week'],
                        'day' => $activity['day'],
                        'activity_id' => $exercise,
                        'type' => Activity::ACTIVITY_TYPE_EXERCISE,
                        'created_by' => isset($existedExercise) ? $existedExercise['created_by'] : $createdBy,
                    ];

                    $customExercise = current(array_filter($customExercises, function ($c) use ($exercise, $existedExercise) {
                        return $c['id'] === $exercise;
                    }));

                    if ($customExercise) {
                        $updateFields['sets'] = $customExercise['sets'];
                        $updateFields['reps'] = $customExercise['reps'];
                        $updateFields['additional_information'] = $customExercise['additional_information'] ?? null;
                    }

                    $activityObj = Activity::updateOrCreate(
                        ['id' => isset($existedExercise) ? $existedExercise['id'] : null],
                        $updateFields,
                    );
                    $activityIds[] = $activityObj->id;
                }
                // TODO: move to Queued Event Listeners.
                Http::post(env('ADMIN_SERVICE_URL') . '/exercise/mark-as-used/by-ids', [
                    'exercise_ids' => $exercises,
                ]);
            }

            if (count($materials) > 0) {
                foreach ($materials as $material) {
                    $existedMaterial = Activity::where('activity_id', $material)
                        ->where('type', Activity::ACTIVITY_TYPE_MATERIAL)
                        ->where('treatment_plan_id', $treatmentPlanId)
                        ->where('day', $activity['day'])
                        ->where('week', $activity['week'])
                        ->first();

                    $activityObj = Activity::updateOrCreate(
                        [
                            'id' => isset($existedMaterial) ? $existedMaterial['id'] : null,
                        ],
                        [
                            'treatment_plan_id' => $treatmentPlanId,
                            'week' => $activity['week'],
                            'day' => $activity['day'],
                            'activity_id' => $material,
                            'type' => Activity::ACTIVITY_TYPE_MATERIAL,
                            'created_by' => isset($existedMaterial) ? $existedMaterial['created_by'] : $createdBy,
                        ],
                    );
                    $activityIds[] = $activityObj->id;
                }
                // TODO: move to Queued Event Listeners.
                Http::post(env('ADMIN_SERVICE_URL') . '/education-material/mark-as-used/by-ids', [
                    'material_ids' => $materials,
                ]);
            }

            if (count($questionnaires) > 0) {
                foreach ($questionnaires as $questionnaire) {
                    $existedQuestionnaire = Activity::where('activity_id', $questionnaire)
                        ->where('type', Activity::ACTIVITY_TYPE_QUESTIONNAIRE)
                        ->where('treatment_plan_id', $treatmentPlanId)
                        ->where('day', $activity['day'])
                        ->where('week', $activity['week'])
                        ->first();

                    $activityObj = Activity::firstOrCreate(
                        [
                            'id' => isset($existedQuestionnaire) ? $existedQuestionnaire['id'] : null,
                        ],
                        [
                            'treatment_plan_id' => $treatmentPlanId,
                            'week' => $activity['week'],
                            'day' => $activity['day'],
                            'activity_id' => $questionnaire,
                            'type' => Activity::ACTIVITY_TYPE_QUESTIONNAIRE,
                            'created_by' => isset($existedMaterial) ? $existedMaterial['created_by'] : $createdBy,
                        ],
                    );
                    $activityIds[] = $activityObj->id;
                }
                // TODO: move to Queued Event Listeners.
                $access_token = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);
                Http::withToken($access_token)->post(env('ADMIN_SERVICE_URL') . '/questionnaire/mark-as-used/by-ids', [
                    'questionnaire_ids' => $questionnaires,
                    'is_used' => true
                ]);
            }
        }

        // Unmark as used for unselect questionnaires.
        $unSelectedQuestionnaireIds = Activity::where('treatment_plan_id', $treatmentPlanId)
            ->where('type', Activity::ACTIVITY_TYPE_QUESTIONNAIRE)
            ->whereNotIn('id', $activityIds)
            ->pluck('activity_id');

        $ongoingTreatmentPlanIds = TreatmentPlan::whereDate('start_date', '<=', Carbon::now())
            ->where('id', '<>', $treatmentPlanId)
            ->whereDate('end_date', '>=', Carbon::now())
            ->pluck('id');

        $questionnaireInUsed = Activity::where('type', Activity::ACTIVITY_TYPE_QUESTIONNAIRE)->whereIn('activity_id', $unSelectedQuestionnaireIds)->whereIn('treatment_plan_id', $ongoingTreatmentPlanIds)->get();

        if (count($questionnaireInUsed) == 0 && count($unSelectedQuestionnaireIds) > 0) {
            $access_token = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);
            Http::withToken($access_token)->post(env('ADMIN_SERVICE_URL') . '/questionnaire/mark-as-used/by-ids', [
                'questionnaire_ids' => $unSelectedQuestionnaireIds,
                'is_used' => false
            ]);
        }

        // Remove not selected activities.
        Activity::where('treatment_plan_id', $treatmentPlanId)
            ->where('type', '<>', Activity::ACTIVITY_TYPE_GOAL)
            ->whereNotIn('id', $activityIds)
            ->get()
            ->each(function ($activity) {
                $activity->delete();
            });
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return bool[]
     */
    public function completeActivity(Request $request)
    {
        $user = Auth::user();
        $activities = json_decode($request[0], true);
        $timezone = null;
        foreach ($activities as $activity) {
            $activityObj = Activity::find($activity['id']);
            // The therapist may have removed the activity from the plan while the completion waited in the app's offline queue.
            if (!$activityObj) {
                continue;
            }
            $timezone = $activity['timezone'] ?? $timezone;
            $activityObj->update([
                'completed' => true,
                'pain_level' => $activity['pain_level'] ?? null,
                'completed_sets' => $activity['sets'] ?? null,
                'completed_reps' => $activity['reps'] ?? null,
                'submitted_date' => now(),
            ]);

            // Calculate completed percent and total pain threshold.
            event(new PodcastCalculatorEvent($activity));
        }

        $nowLocal = Carbon::now($timezone);
        $ongoingTreatmentPlan = $user->treatmentPlans()
            ->whereDate('start_date', '<=', $nowLocal)
            ->whereDate('end_date', '>=', $nowLocal)
            ->first();
        if (!$ongoingTreatmentPlan) {
            return ['success' => true];
        }
        // Update user daily task.
        $submittedActivity = Activity::where('treatment_plan_id', $ongoingTreatmentPlan->id)
            ->where('type', '<>', Activity::ACTIVITY_TYPE_QUESTIONNAIRE)
            ->where('completed', 1)
            ->whereDate('submitted_date', '>=', $nowLocal->startOfDay())
            ->whereDate('submitted_date', '<=', $nowLocal->endOfDay())
            ->get();
        $init_daily_tasks = $user->init_daily_tasks;
        if ($submittedActivity->count() <= 1) {
            $init_daily_tasks = $user->init_daily_tasks + 1;
        }
        $user->update([
            'init_daily_tasks' => $init_daily_tasks,
            'daily_tasks' => $init_daily_tasks > $user->daily_tasks ? $init_daily_tasks : $user->daily_tasks,
        ]);

        return ['success' => true];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/treatment-plan/get-treatment-plan-detail',
        tags: ['Treatment plan'],
        summary: 'Get treatment plan detail',
        operationId: 'getTreatmentPlanDetail',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'query',
                description: 'Treatment plan id',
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
    public function getActivities(Request $request)
    {
        if ($request->has('treatment_plan_id')) {
            $includedGoals = false;
            $treatmentPlan = TreatmentPlan::where('id', $request->input('treatment_plan_id'))->firstOrFail();
        } else {
            $includedGoals = true;
            // Get on-going treatment plan.
            $treatmentPlan = TreatmentPlan::where('patient_id', Auth::id())
                ->whereDate('start_date', '<=', Carbon::now())
                ->whereDate('end_date', '>=', Carbon::now())
                ->first();
        }

        $data = [];
        if ($treatmentPlan) {
            $activityData = TreatmentActivityHelper::getActivities($treatmentPlan, $request, $includedGoals);
            $data = array_merge($treatmentPlan->toArray(), [
                'goals' => GoalResource::collection($treatmentPlan->goals),
                'activities' => $activityData['activities'],
                'previewData' => $activityData['previewData'],
            ]);
        }
        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     * @deprecated It is wrong with goal activity count, use getActivities() instead of, then count in FE
     *
     */
    public function getSummary(Request $request)
    {
        $date = date_create_from_format(config('settings.date_format'), $request->input('today'));
        $treatmentPlan = TreatmentPlan::where('patient_id', Auth::id())
            ->where('start_date', '<=', $date->format(config('settings.defaultTimestampFormat')))
            ->where('end_date', '>=', $date->format(config('settings.defaultTimestampFormat')))
            ->firstOrFail();

        $startDate = $treatmentPlan->start_date;
        $diff = $date->diff($startDate);
        $days = $diff->days;
        $day = $days % 7 + 1;
        $week = floor($days / 7) + 1;
        $activities = Activity::where('week', $week)
            ->where('day', $day)
            ->where('treatment_plan_id', $treatmentPlan->id)
            ->get();
        $data = [
            'all' => $activities->count(),
            'completed' => $activities->sum('completed'),
        ];

        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return bool[]
     */
    public function completeQuestionnaire(Request $request)
    {
        $user = Auth::user();
        $questionnaireAnswers = json_decode($request[0], true);
        $timezone = null;
        foreach ($questionnaireAnswers as $questionnaireAnswer) {
            $activityObj = Activity::find($questionnaireAnswer['id']);
            if (!$activityObj) {
                continue;
            }
            $timezone = $questionnaireAnswer['timezone'] ?? $timezone;
            $access_token = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/get-questionnaire-by-id', [
                'id' => $activityObj->activity_id,
            ]);
            $questionnaire = $response->json('data');
            // A questionnaire missing from the library (hard deleted) can't be scored, but the patient's answers are still kept.
            $questions = $questionnaire['questions'] ?? null;

            foreach ($questionnaireAnswer['answers'] as $key => $answer) {
                $question = $questions === null ? null : Arr::first($questions, function ($item) use ($key) {
                    return $item['id'] === $key;
                });

                if ($question || $questions === null) {
                    $score = null;
                    if ($question && $question['mark_as_countable']) {
                        $questionAnswers = $question['answers'];
                        if ($questionAnswers) {
                            if ($question['type'] === QuestionnaireAnswer::QUESTIONNAIRE_TYPE_CHECKBOX) {
                                $selectedAnswers = array_filter($questionAnswers, function ($questionAnswer) use ($answer) {
                                    return in_array($questionAnswer['id'], $answer);
                                });
                                $values = array_column($selectedAnswers, 'value');
                                $score = array_sum($values);
                            } else if ($question['type'] === QuestionnaireAnswer::QUESTIONNAIRE_TYPE_MULTIPLE) {
                                $selectedAnswer = Arr::first($questionAnswers, function ($item) use ($answer) {
                                    return $item['id'] === $answer;
                                });
                                if ($selectedAnswer) {
                                    $score = $selectedAnswer['value'];
                                }
                            } else if ($question['type'] === QuestionnaireAnswer::QUESTIONNAIRE_TYPE_OPEN_NUMBER) {
                                $score = $questionAnswers[0]['value'];
                            }
                        }
                    }
                    QuestionnaireAnswer::create([
                        'activity_id' => $questionnaireAnswer['id'],
                        'question_id' => $key,
                        'answer' => serialize($answer),
                        'score' => $score,
                    ]);
                }
            }

            $activityObj->update([
                'completed' => true,
                'submitted_date' => now(),
            ]);

            // Calculate completed percent and total pain threshold.
            event(new PodcastCalculatorEvent(['id' => $activityObj->id]));
        }

        $nowLocal = Carbon::now($timezone);
        $ongoingTreatmentPlan = $user->treatmentPlans()
            ->whereDate('start_date', '<=', $nowLocal)
            ->whereDate('end_date', '>=', $nowLocal)
            ->first();

        if (!$ongoingTreatmentPlan) {
            return ['success' => true];
        }

        // Update user daily answers completed.
        $submittedQuestionnaire = Activity::where('treatment_plan_id', $ongoingTreatmentPlan->id)
            ->where('type', Activity::ACTIVITY_TYPE_QUESTIONNAIRE)
            ->where('completed', 1)
            ->whereDate('submitted_date', '>=', $nowLocal->startOfDay())
            ->whereDate('submitted_date', '<=', $nowLocal->endOfDay())
            ->get();
        $init_daily_answers = $user->init_daily_answers;
        if ($submittedQuestionnaire->count() <= 1) {
            $init_daily_answers = $user->init_daily_answers + 1;
        }
        $user->update([
            'init_daily_answers' => $init_daily_answers,
            'daily_answers' => $init_daily_answers > $user->daily_answers ? $init_daily_answers : $user->daily_answers,
        ]);

        return ['success' => true];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function completeGoal(Request $request)
    {
        $goals = json_decode($request[0], true);
        foreach ($goals as $goal) {
            $activity = Activity::firstOrCreate([
                'satisfaction' => $goal['satisfaction'],
                'week' => $goal['week'],
                'day' => $goal['day'],
                'type' => Activity::ACTIVITY_TYPE_GOAL,
                'completed' => true,
                'activity_id' => $goal['goal_id'],
                'treatment_plan_id' => $goal['treatment_plan_id'],
            ]);

            // Calculate completed percent and total pain threshold.
            event(new PodcastCalculatorEvent(['id' => $activity->id]));
        }
        return ['success' => true];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response
     * @throws \Mpdf\MpdfException
     */
    public function exportOnGoing(Request $request)
    {
        $user = Auth::user();
        $request['lang'] = $user->language_id;

        $treatmentPlan = TreatmentPlan::where('patient_id', Auth::id())
            ->whereDate('start_date', '<=', Carbon::now())
            ->whereDate('end_date', '>=', Carbon::now())
            ->firstOrFail();

        $treatmentPlanExport = new TreatmentPlanExport($treatmentPlan, $request, true);
        return $treatmentPlanExport->inlineResponse();
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\TreatmentPlan $treatmentPlan
     *
     * @return \Illuminate\Http\Response
     * @throws \Mpdf\MpdfException
     */
    public function export(Request $request, $id)
    {
        $treatmentPlan = TreatmentPlan::findOrFail($id);
        if (Auth::check()) {
            $user = Auth::user();
            $request['lang'] = $user->language_id;
        }

        $treatmentPlanExport = new TreatmentPlanExport($treatmentPlan, $request);
        return $treatmentPlanExport->inlineResponse();
    }

    /**
     * @param string $startDate
     * @param string $endDate
     * @param integer $therapistId
     * @param integer|null $treatmentId
     *
     * @return array
     */
    private function validateOngoingTreatmentOverLimit($startDate, $endDate, $therapistId, $treatmentId = null)
    {
        $ongoingTreatmentLimit = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/get-patient-limit', [
                'therapist_id' => $therapistId,
            ]);

        $therapistOngoingTreatment = DB::table('treatment_plans')
            ->where('created_by', $therapistId)
            ->where(function ($query) use ($startDate, $endDate) {
                $query->whereBetween('start_date', [$startDate, $endDate])
                    ->orWhereBetween('end_date', [$startDate, $endDate])
                    ->orWhere('start_date', '<', $startDate)->where('end_date', '>', $startDate);
            });

        if ($treatmentId) {
            $therapistOngoingTreatment->where('treatment_plans.id', '!=', $treatmentId);
        }

        if ($therapistOngoingTreatment->count() >= (int)$ongoingTreatmentLimit->body()) {
            return ['success' => false, 'message' => 'error_message.ongoing_treatment_create.full_limit', 'limit' => (int)$ongoingTreatmentLimit->body()];
        } else {
            return [];
        }
    }

    /**
     * @param Request $request
     * @return mixed
     */
    public function getUsedDisease(Request $request)
    {
        $diseaseId = $request->input('disease_id');
        $treatmentPlans = TreatmentPlan::where('disease_id', $diseaseId)->count();

        return $treatmentPlans > 0 ? true : false;
    }

    /**
     * @param Request $request
     * @return mixed
     */
    public function getUsedHealthCondition(Request $request)
    {
        $healthConditionId = $request->input('health_condition_id');
        $treatmentPlans = TreatmentPlan::where('health_condition_id', $healthConditionId)->count();

        return $treatmentPlans > 0 ? true : false;
    }

    /**
     * @param Request $request
     * @return \Illuminate\Support\Collection
     */
    public function getTreatmentPlanForGlobalData(Request $request)
    {
        $yesterday = Carbon::yesterday();

        if ($request->has('all')) {
            $treatmentPlans = TreatmentPlan::all();
        } else {
            $treatmentPlans = TreatmentPlan::whereDate('updated_at', '>=', $yesterday->startOfDay())
                ->whereDate('updated_at', '<=', $yesterday->endOfDay())
                ->get();
        }

        return $treatmentPlans;
    }
}
