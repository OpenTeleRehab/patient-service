<?php

namespace App\Http\Controllers;

use App\Http\Resources\ExternalPatientResource;
use App\Models\InternationalClassificationDisease;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use OpenApi\Spec as OA;

class ExternalApiController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/external/patients',
        tags: ['External'],
        summary: 'Patient list',
        operationId: 'patientList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Current page',
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'page_size',
                in: 'query',
                description: 'Limit',
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'id',
                in: 'query',
                description: 'Identifier to search for',
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Name to search for',
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'age',
                in: 'query',
                description: 'Age to search for',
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
    public function getPatients(Request $request)
    {
        $data = $request->all();
        $pageSize = $request->input('pageSize', 10);

        $response = Http::get(env('ADMIN_SERVICE_URL') . '/country');
        $json = $response->json();
        $countries = $json['data'];
        $query = User::where('email', '!=', env('KEYCLOAK_BACKEND_USERNAME'))->orWhereNull('email');
        if (isset($data['id'])) {
            $query->where('id', $data['id']);
        }

        if (isset($data['enabled'])) {
            $query->where('enabled', boolval($data['enabled']));
        }

        if (isset($data['name'])) {
            $query->whereAny(['first_name', 'last_name'], 'like', '%' . $data['name'] . '%');
        }

        if (isset($data['age'])) {
            $query->whereRaw('YEAR(NOW()) - YEAR(date_of_birth) = ?', $data['age']);
        }

        $users = $query->paginate($pageSize);

        $patients = ExternalPatientResource::collection($users->map(function ($user) use ($countries) {
            return new ExternalPatientResource($user, $countries);
        }));

        $baseUrl = url(env('APP_URL') . '/api/patient/external/patients');

        $queryParams = http_build_query(array_merge($request->except('page'), [
            'pageSize' => $pageSize,
        ]));

        return [
            'resourceType' => 'Bundle',
            'type' => 'searchset',
            'total' => $users->total(),
            'entry' => $patients,
            'link' => [
                [
                    'relation' => 'self',
                    'url' => $baseUrl . '?' . $queryParams . '&page=' . $users->currentPage(),
                ],
                $users->currentPage() < $users->lastPage() ?
                [
                    'relation' => 'next',
                    'url' => $baseUrl . '?' . $queryParams . '&page=' . ($users->currentPage() + 1),
                ]
                : [
                    'relation' => 'previous',
                    'url' => $baseUrl . '?' . $queryParams . '&page=' . ($users->currentPage() - 1),
                ],
            ],
        ];
    }

    /**
     * @param int $id
     *
     * @return ExternalPatientResource | JsonResponse
     */
    #[OA\Operation\Get(
        path: '/api/external/patients/{id}',
        tags: ['External'],
        summary: 'Patient',
        operationId: 'patient',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Current page',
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
    public function getPatient($id)
    {
        $patient = User::find($id);
        if (!$patient) {
            return response()->json([
                'resourceType' => 'OperationOutcome',
                'issue' => [
                    'severity' => 'error',
                    'code' => 'not-found',
                    'details' => [
                        'text' => 'Patient not found',
                    ],
                ],
            ], 404);
        }

        return new ExternalPatientResource($patient);
    }
}
