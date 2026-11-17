<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;
use OpenApi\Spec as OA;

class SettingController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     *
     * @return \Illuminate\Http\Response
     */
    #[OA\Operation\Get(
        path: '/api/app/settings',
        tags: ['Settings'],
        summary: 'Get a setting of application',
        operationId: 'getAppVersion',
        parameters: [
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Required name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
        ],
    )]
    public function getSetting(Request $request)
    {
        $setting = Setting::where('name', $request->input('name'))
                    ->first();
        if (!$setting) {
            return ['success' => false];
        }
        return ['success' => true, 'data' => $setting->value];
    }
}
