<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Forwarder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use OpenApi\Spec as OA;

class ActivityController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/activities/list/by-filters',
        tags: ['Activity'],
        summary: 'Activities list by filters',
        operationId: 'activitiesListByFilters',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'activity_id',
                in: 'query',
                description: 'Activity id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'type',
                required: false,
                schema: new OA\Schema(type: 'string', enum: ['exercise', 'material', 'questionnaire']),
            ),
            new OA\Parameter(
                name: 'completed',
                in: 'query',
                description: 'completed',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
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
        $query = Activity::query();

        $query->whereHas('treatmentPlan', function ($q) {
            $q->whereHas('user', function ($q) {
                $q->whereNull('deleted_at');
            });
        });

        if ($request->has('type')) {
            $query->where('type', $request->input('type'));
        }
        if ($request->has('activity_id')) {
            $query->where('activity_id', $request->input('activity_id'));
        }
        if ($request->has('completed')) {
            $query->where('completed', $request->boolean('completed'));
        }
        $activities = $query->with(['treatmentPlan', 'treatmentPlan.user'])->with('answers')->get();

        return ['success' => true, 'data' => $activities];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/activities/list/by-ids',
        tags: ['Activity'],
        summary: 'Activities list by ids',
        operationId: 'activitiesListByIds',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'activity_ids[]',
                in: 'query',
                description: 'Activity ids',
                required: true,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'type',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['exercise', 'material', 'questionnaire']),
            ),
            new OA\Parameter(
                name: 'day',
                in: 'query',
                description: 'day',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'week',
                in: 'query',
                description: 'week',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'treatment_plan_id',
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
    public function getByIds(Request $request)
    {
        $activityIds = $request->input('activity_ids', []);
        $treatmentPlanId = $request->input('treatment_plan_id');
        $type = $request->input('type');
        $day = $request->input('day');
        $week = $request->input('week');
        $activities = Activity::whereIn('activity_id', $activityIds)
            ->where('type', $type)
            ->where('treatment_plan_id', $treatmentPlanId)
            ->where('day', $day)
            ->where('week', $week)
            ->get();

        $activitiesObjIds = [];
        $result = [];
        foreach ($activities as $activity) {
            $response = $this->getActivitiesFromAdminService($activity->type, $activity->activity_id, $request);
            if (!empty($response) && $response->successful()) {
                if ($response->json()['data']) {
                    $activityObj = $response->json()['data'][0];
                    $activityObj['id'] = $activity->activity_id;

                    // Custom Sets/Reps in Treatment.
                    if ($activity->sets !== null) {
                        $activityObj['sets'] = $activity->sets;
                    }
                    if ($activity->reps !== null) {
                        $activityObj['reps'] = $activity->reps;
                    }
                } else {
                    continue;
                }
            }

            $result[] = array_merge([
                'created_by' => $activity->created_by,
                'additional_information' => $activity->additional_information,
            ], $activityObj);

            array_push($activitiesObjIds, $activity->activity_id);
        }

        if ($activityIds) {
            if ($activitiesObjIds) {
                $newActivityIds = array_values(array_diff($activityIds, $activitiesObjIds));
            } else {
                $newActivityIds = $activityIds;
            }

            $newActivityObj = [];
            foreach ($newActivityIds as $id) {
                $response = $this->getActivitiesFromAdminService($type, $id, $request);
                if (!empty($response) && $response->successful()) {
                    if ($response->json()['data']) {
                        $newActivityObj = $response->json()['data'][0];
                    } else {
                        continue;
                    }
                }

                array_push($result, $newActivityObj);
            }
        }

        return ['success' => true, 'data' => $result];
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/activities/delete/by-ids',
        tags: ['Activity'],
        summary: 'Activities delete by ids',
        operationId: 'activitiesDeleteByIds',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'activity_ids[]',
                in: 'query',
                description: 'Activity ids',
                required: true,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'type',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['exercise', 'material', 'questionnaire']),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public static function deleteByIds(Request $request)
    {
        $activitiesIds = $request->input('activity_ids', []);

        $type = $request->input('type');
        Activity::where('type', $type)->whereIn('activity_id', $activitiesIds)->delete();

        return ['success' => true, 'message' => 'message.activity_delete'];
    }

    /**
     * @param string $type
     * @param integer $activityIds
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Client\Response
     */
    private function getActivitiesFromAdminService($type, $activityIds, Request $request)
    {
        $access_token = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);

        if ($type === Activity::ACTIVITY_TYPE_EXERCISE) {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/exercise/list/by-ids', [
                'exercise_ids' => [$activityIds],
                'lang' => $request->input('lang'),
            ]);
        } elseif ($type === Activity::ACTIVITY_TYPE_MATERIAL) {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/education-material/list/by-ids', [
                'material_ids' => [$activityIds],
                'lang' => $request->input('lang'),
            ]);
        } else {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/questionnaire/list/by-ids', [
                'questionnaire_ids' => [$activityIds],
                'lang' => $request->input('lang'),
            ]);
        }

        return $response;
    }
}
