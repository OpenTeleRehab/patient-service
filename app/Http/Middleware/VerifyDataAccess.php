<?php

namespace App\Http\Middleware;

use App\Models\Appointment;
use App\Models\AssistiveTechnology;
use App\Models\Forwarder;
use App\Models\TreatmentPlan;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class VerifyDataAccess
{
    /**
     * Route parameters that identify a patient-owned resource, mapped to their model.
     *
     * Access to these resources is verified against the patient they belong to. Routes must name their
     * parameters `{patient_id}`, `{treatment_plan_id}`, `{assistive_technology_id}` or `{appointment_id}`
     * to be covered by this check. To protect a new resource type, add its parameter and model here.
     */
    private const PATIENT_RESOURCE_PARAMS = [
        'treatment_plan_id' => TreatmentPlan::class,
        'assistive_technology_id' => AssistiveTechnology::class,
        'appointment_id' => Appointment::class,
    ];

    /**
     * Resolve the patient targeted by the request.
     *
     * The patient ID can come from the `patient_id` request value, the `{patient_id}` route parameter, or the
     * patient that a referenced resource belongs to (route parameter or `treatment_plan_id` request value).
     * A valid request targets a single patient, so all of these must point to the same patient. Otherwise the
     * request is rejected, so it can't reach another therapist's patient by also sending the ID of one of the
     * caller's own patients.
     *
     * @param \Illuminate\Http\Request $request
     * @return int|null|false The patient ID, null if the request targets no patient, or false if a referenced
     *                        resource does not exist or the IDs point to different patients.
     */
    private function getRequestedPatientId(Request $request)
    {
        // Patient ID sent as a request value or in the route (e.g. /patient/id/{patient_id}).
        $patientId = $request->input('patient_id');
        if (!$this->isSamePatient($patientId, $request->route('patient_id'))) {
            return false;
        }
        $patientId = $patientId ?: $request->route('patient_id');

        // Patient of a referenced resource (e.g. /patient-treatment-plan/{treatment_plan_id}).
        foreach (self::PATIENT_RESOURCE_PARAMS as $param => $model) {
            $resourceId = $request->route($param);

            // The treatment plan list and detail endpoints receive the plan ID as a request value (`?treatment_plan_id=`).
            if (!$resourceId && $param === 'treatment_plan_id') {
                $resourceId = $request->input('treatment_plan_id');
            }

            if (!$resourceId) {
                continue;
            }

            $resource = $model::where('id', $resourceId)->first(['patient_id']);
            if (!$resource || !$this->isSamePatient($patientId, $resource->patient_id)) {
                return false;
            }
            $patientId = $patientId ?: $resource->patient_id;
        }

        return $patientId ? (int)$patientId : null;
    }

    /**
     * Check that two patient IDs refer to the same patient. An empty ID matches any patient.
     *
     * @param mixed $patientId
     * @param mixed $otherPatientId
     * @return bool
     */
    private function isSamePatient($patientId, $otherPatientId): bool
    {
        return !$patientId || !$otherPatientId || (int)$patientId === (int)$otherPatientId;
    }

    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $countryHeader = $request->header('Country');
        $countryId = $request->input('country_id') ?? $request->input('country');
        $clinicId = $request->input('clinic_id') ?? $request->input('clinic');
        $therapistId = $request->input('therapist_id') ?? $request->input('therapist');
        $patientId = $request->input('patient_id');
        $user = Auth::user();

        if ($user->email == env('KEYCLOAK_BACKEND_CLIENT')) {
            if (!empty($request->header('int-country-id'))) {
                $user->country_id = (int)$request->header('int-country-id');
            }

            if (!empty($request->header('int-region-id'))) {
                $user->region_id = (int)$request->header('int-region-id');
            }

            if (!empty($request->header('int-province-id'))) {
                $user->province_id = (int)$request->header('int-province-id');
            }

            if (!empty($request->header('int-therapist-user-id'))) {
                $user->therapist_user_id = (int)$request->header('int-therapist-user-id');
            }

            if (!empty($request->header('int-clinic-id'))) {
                $user->clinic_id = (int)$request->header('int-clinic-id');
            }

            if (!empty($request->header('int-phc-service-id'))) {
                $user->phc_service_id = (int)$request->header('int-phc-service-id');
            }

            if (!empty($request->header('int-user-type'))) {
                $user->user_type = $request->header('int-user-type');
            }

            if (!empty($request->header('int-language-id'))) {
                $user->language_id = (int)$request->header('int-language-id');
            }

            if (!empty($request->header('int-admin-user-id'))) {
                $user->admin_user_id = (int)$request->header('int-admin-user-id');
            }

            if (!empty($request->header('int-region-ids'))) {
                $user->region_ids = $request->header('int-region-ids');
            }
        }

        $deny = fn() => response()->json(['message' => 'Access denied'], 403);

        // Early exit: skip validation if minimal params or backend client
        if ($user && $user->email === env('KEYCLOAK_BACKEND_CLIENT')) {
            $patientId = $this->getRequestedPatientId($request);
            if ($patientId === false) {
                return $deny();
            }

            if ($patientId) {
                $query = User::withTrashed()->where('id', (int)$patientId);

                // Add filters only if values exist
                if ($countryId) {
                    $query->where('country_id', (int)$countryId);
                }

                if ($user->user_type === User::GROUP_THERAPIST && $clinicId) {
                    $query->where('clinic_id', (int)$clinicId);
                }

                if ($user->user_type === User::GROUP_PHC_WORKER && $user->phc_service_id) {
                    $query->where('phc_service_id', (int)$user->phc_service_id);
                }

                $id = $therapistId ?? $user->therapist_user_id;
                if ($id) {
                    if ($user->user_type === User::GROUP_THERAPIST) {
                        $query->where(function ($q) use ($id) {
                            $q->where('therapist_id', (int)$id)
                                ->orWhereJsonContains('secondary_therapists', (int)$id);
                        });

                    } else if ($user->user_type === User::GROUP_PHC_WORKER) {
                        $query->where(function ($q) use ($id) {
                            $q->where('phc_worker_id', (int)$id)
                                ->orWhereJsonContains('supplementary_phc_workers', (int)$id);
                        });
                    }
                }

                // If no matching user found, deny access
                if (!$query->exists()) {
                    return $deny();
                }
            }

            return $next($request);
        }

        // Verify if the auth user belongs to their assigned country
        if ($user && isset($countryId) && (int)$user->country_id !== (int)$countryId) {
            return $deny();
        }

        // Verify if the auth user belongs to their assigned clinic
        if ($user && isset($clinicId) && (int)$user->clinic_id !== (int)$clinicId) {
            return $deny();
        }

        // Verify if the auth user therapist or phc worker is the same as the requested therapist/phc worker id
        if ($user && isset($therapistId)) {
            // For therapist's patient user
            if ($user->therapist_id && !$user->phc_worker_id && (int)$user->therapist_id !== (int)$therapistId && !in_array((int) $therapistId, $user->secondary_therapists ?? [])) {
                return $deny();
            } else if ($user->therapist_id && $user->phc_worker_id && (int)$user->therapist_id !== (int)$therapistId && (int)$user->phc_worker_id !== (int)$therapistId && !in_array((int) $therapistId, $user->supplementary_phc_workers ?? [])) {
                // For therapist & phc worker's share patient user
                return $deny();
            } else if ($user->phc_worker_id && !$user->therapist_id && (int)$user->phc_worker_id !== (int)$therapistId && !in_array((int) $therapistId, $user->supplementary_phc_workers ?? [])) {
                // For phc worker's patient user
                return $deny();
            } else if ($patientId) {
                $hasAccess = User::where('id', $patientId)
                    ->where(function ($q) use ($therapistId) {
                        $q->where('therapist_id', $therapistId)->orWhere('phc_worker_id', $therapistId)
                            ->orWhereJsonContains('secondary_therapists', (int)$therapistId)
                            ->orWhereJsonContains('supplementary_phc_workers', (int)$therapistId);
                    })
                    ->exists();
                if (!$hasAccess) {
                    return $deny();
                }
            }
        }

        // Verify if the auth user is the same as the requested patient id
        if ($user && isset($patientId) && (int)$user->id !== (int)$patientId) {
            return $deny();
        }

        // The same for the patient id in the route (e.g. /patient/{patient_id})
        $routePatientId = $request->route('patient_id');
        if ($user && $routePatientId !== null && (int)$user->id !== (int)$routePatientId) {
            return $deny();
        }

        // Country header check
        if ($countryHeader) {
            $country = Cache::remember("country_iso_code_{$countryHeader}", 86400, function () use ($countryHeader) {
                $accessToken = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);
                $response = Http::withToken($accessToken)->get(
                    env('ADMIN_SERVICE_URL') . '/get-country-by-iso-code',
                    ['iso_code' => $countryHeader]
                );

                return $response->successful() ? $response->json('data') : null;
            });

            if (!$country || !isset($country['id'])) {
                return response()->json(['message' => 'Invalid or unrecognized country.'], 404);
            }

            if ($user && $user->country_id !== (int)$country['id']) {
                return $deny();
            }
        }

        return $next($request);
    }
}
