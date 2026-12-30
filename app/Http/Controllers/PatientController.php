<?php

namespace App\Http\Controllers;

use App\Exceptions\PhoneServiceException;
use App\Exports\PatientDataZip;
use App\Helpers\CallTokenService;
use App\Helpers\PhoneHelper;
use App\Helpers\PatientExportHelper;
use App\Helpers\RocketChatHelper;
use App\Helpers\TherapistServiceHelper;
use App\Helpers\TranslationHelper;
use App\Helpers\UserHelper;
use App\Http\Controllers\Concerns\FiltersByAge;
use App\Http\Requests\StorePatientRequest;
use App\Http\Requests\UpdatePatientRequest;
use App\Http\Resources\PatientForTherapistRemoveResource;
use App\Http\Resources\PatientOfRemovePhcWorkerResource;
use App\Http\Resources\PatientRawDataResource;
use App\Http\Resources\PatientList2Resource;
use App\Http\Resources\PatientListResource;
use App\Http\Resources\PatientResource;
use App\Http\Resources\UserChatResource;
use App\Http\Resources\PatientListMobileResource;
use App\Http\Resources\ProfileResource;
use App\Jobs\NotifyNewPatient;
use App\Models\Activity;
use App\Models\AssistiveTechnology;
use App\Models\Forwarder;
use App\Models\TreatmentPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Helpers\CryptHelper;
use App\Models\Appointment;
use OpenApi\Spec as OA;

class PatientController extends Controller
{
    use FiltersByAge;

    /** What patients may change of their own account; the rest is their health workers' to change. */
    private const PATIENT_EDITABLE_FIELDS = ['first_name', 'last_name', 'gender', 'date_of_birth', 'language_id'];

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/patient',
        tags: ['Patient'],
        summary: 'Patient list',
        operationId: 'patientList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'therapist_id',
                in: 'query',
                description: 'Therapist id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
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
        $user = Auth::user();

        $query = User::query();

        if ($user->user_type === User::GROUP_THERAPIST) {
            $query->with('lastReferral')->where(function ($query) use ($user) {
                $query->where('therapist_id', $user->therapist_user_id)->orWhereJsonContains('secondary_therapists', intval($user->therapist_user_id));
            });
        }

        if ($user->user_type === User::GROUP_PHC_WORKER) {
            $query->with('lastReferral')->where(function ($query) use ($user) {
                $query->where('phc_worker_id', $user->therapist_user_id)->orWhereJsonContains('supplementary_phc_workers', intval($user->therapist_user_id));
            });
        }

        if (isset($data['enabled'])) {
            $query->where('enabled', boolval($data['enabled']));
        }

        if (isset($data['search_value'])) {
            if ($request->input('type') === User::ADMIN_GROUP_GLOBAL_ADMIN) {
                $query->where(function ($query) use ($data) {
                    $query->where('identity', 'like', '%' . $data['search_value'] . '%');
                });
            } else {
                $query->where(function ($query) use ($data) {
                    $query->where('identity', 'like', '%' . $data['search_value'] . '%')
                        ->orWhere('first_name', 'like', '%' . $data['search_value'] . '%')
                        ->orWhere('last_name', 'like', '%' . $data['search_value'] . '%')
                        ->orWhereHas('appointments', function ($query) use ($data) {
                            $query->where('start_date', '>', Carbon::now())
                                ->limit(1);
                        })->whereHas('appointments', function (Builder $query) use ($data) {
                            $query->whereDate('start_date', 'like', '%' . $data['search_value'] . '%');
                        })->orWhereHas('treatmentPlans', function (Builder $query) use ($data) {
                            $query->where('name', 'like', '%' . $data['search_value'] . '%');
                        });
                });
            }
        }

        if (isset($data['filters'])) {
            $filters = $request->input('filters');
            $therapist_id = $data['therapist_id'] ?? '';
            $phcWorkerId = $user->user_type === User::GROUP_PHC_WORKER ? $user->therapist_user_id : '';
            $laguageId = $user->language_id;
            $query->where(function ($query) use ($filters, $therapist_id, $phcWorkerId, $laguageId) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'date_of_birth') {
                        $dateOfBirth = date_create_from_format('d/m/Y', $filterObj->value);
                        $query->where('date_of_birth', date_format($dateOfBirth, config('settings.defaultTimestampFormat')));
                    } elseif (($filterObj->columnName === 'region' || $filterObj->columnName === 'clinic') && $filterObj->value !== '') {
                        $query->where('clinic_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'country' && $filterObj->value !== '') {
                        $query->where('country_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'phc_service' && $filterObj->value !== '') {
                        $query->where('phc_service_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'treatment_status') {
                        if ($filterObj->value == User::FINISHED_TREATMENT_PLAN) {
                            $query->whereHas('treatmentPlans', function (Builder $query) {
                                $query->whereDate('end_date', '<', Carbon::now());
                            })->whereDoesntHave('treatmentPlans', function (Builder $query) {
                                $query->whereDate('end_date', '>', Carbon::now());
                            })->whereDoesntHave('treatmentPlans', function (Builder $query) {
                                $query->whereDate('start_date', '<=', Carbon::now())
                                    ->whereDate('end_date', '>=', Carbon::now());
                            });
                        } elseif ($filterObj->value == User::PLANNED_TREATMENT_PLAN) {
                            $query->whereHas('treatmentPlans', function (Builder $query) {
                                $query->whereDate('end_date', '>', Carbon::now());
                            })->whereDoesntHave('treatmentPlans', function (Builder $query) {
                                $query->whereDate('start_date', '<=', Carbon::now())
                                    ->whereDate('end_date', '>=', Carbon::now());
                            });
                        } else {
                            $query->whereHas('treatmentPlans', function (Builder $query) {
                                $query->whereDate('start_date', '<=', Carbon::now())
                                    ->whereDate('end_date', '>=', Carbon::now());
                            });
                        }
                    } elseif ($filterObj->columnName === 'age') {
                        $this->whereAge($query, $filterObj->value);
                    } elseif ($filterObj->columnName === 'ongoing_treatment_plan') {
                        $query->whereHas('treatmentPlans', function (Builder $query) use ($filterObj) {
                            $query->where('name', 'like', '%' .  $filterObj->value . '%')
                                ->whereDate('end_date', '>=', Carbon::now());
                        });
                    } elseif ($filterObj->columnName === 'secondary_therapist') {
                        if ($filterObj->value == User::SECONDARY_TERAPIST) {
                            $query->whereJsonContains('secondary_therapists', intval($therapist_id));
                        } else {
                            $query->where('therapist_id', intval($therapist_id));
                        }
                    } elseif ($filterObj->columnName === 'supplementary_phc_worker') {
                        if ($filterObj->value == User::SUPPLEMENTARY_PHC_WORKER) {
                            $query->whereJsonContains('supplementary_phc_workers', intval($phcWorkerId));
                        } else {
                            $query->where('phc_worker_id', intval($phcWorkerId));
                        }
                    } elseif ($filterObj->columnName === 'next_appointment' && $filterObj->value !== '') {
                        $query->whereHas('appointments', function (Builder $query) use ($filterObj) {
                            $query->active()
                                ->where('start_date', '>', Carbon::now())
                                ->onDay($filterObj->value);
                        });
                    } elseif ($filterObj->columnName === 'transfer') {
                        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                            ->get(env('THERAPIST_SERVICE_URL') . '/transfer/retrieve', [
                                'user_id' => $therapist_id ?: $phcWorkerId,
                                'status' => $filterObj->value,
                                'therapist_type' => 'lead',
                            ]);

                        if ($response->successful()) {
                            $transferPatients = $response->json();
                            $data = $transferPatients['data'] ?? [];
                            $patientIds = array_unique(array_column($data, 'patient_id'));
                            $query->whereIn('id', $patientIds);
                        }
                    } elseif ($filterObj->columnName === 'referral_status') {
                        $query->whereHas('lastReferral', function (Builder $query) use ($filterObj) {
                            $query->where('status', $filterObj->value);
                        });
                    } elseif ($filterObj->columnName === 'date_of_birth_range') {
                        $dateOfBirthFrom = date_create_from_format('d/m/Y', $filterObj->from);
                        $dateOfBirthTo = date_create_from_format('d/m/Y', $filterObj->to);
                        $query->whereBetween('date_of_birth', [date_format($dateOfBirthFrom, config('settings.defaultTimestampFormat')), date_format($dateOfBirthTo, config('settings.defaultTimestampFormat'))]);
                    } elseif ($filterObj->columnName === 'health_condition_groups' && $filterObj->value !== '') {
                        // Fetch ID from AdminService
                        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE))
                            ->get(env('ADMIN_SERVICE_URL') . '/health-condition-groups/find', [
                                'title' => $filterObj->value,
                                'language_id' => $laguageId,
                            ]);
                        if ($response->successful()) {
                            $ids = collect($response->json()['data'])->pluck('id')->toArray();
                            $query->whereHas('treatmentPlans', function (Builder $q) use ($ids) {
                                $q->whereIn('health_condition_group_id', $ids);
                            });
                        }
                    } elseif ($filterObj->columnName === 'health_conditions' && $filterObj->value !== '') {
                        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE))
                            ->get(env('ADMIN_SERVICE_URL') . '/health-conditions/find', [
                                'title' => $filterObj->value,
                                'language_id' => $laguageId,
                            ]);

                        if ($response->successful()) {
                            $ids = collect($response->json()['data'])->pluck('id')->toArray();
                            $query->whereHas('treatmentPlans', function (Builder $q) use ($ids) {
                                $q->whereIn('health_condition_id', $ids);
                            });
                        }
                    } elseif ($filterObj->columnName === 'referred_by' && $filterObj->value !== '') {
                        // referred_by is the lead PHC worker's name, which lives in therapist service.
                        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                            ->get(env('THERAPIST_SERVICE_URL') . '/phc-workers/by-name', [
                                'name' => $filterObj->value,
                            ]);

                        if ($response->successful()) {
                            $query->whereIn('phc_worker_id', $response->json('data', []));
                        }
                    } else {
                        $query->where($filterObj->columnName, 'like', '%' .  $filterObj->value . '%');
                    }
                }
            });
        }

        // For global admin.
        if (isset($data['order_by'])) {
            $query->withTrashed()->orderBy($data['order_by']);
        }

        $patients = $query->paginate($data['page_size']);
        $info = [
            'current_page' => $patients->currentPage(),
            'last_page' => $patients->lastPage(),
            'total_count' => $patients->total(),
        ];

        $patientsCollection = collect($patients->items());

        $phcWorkerIds = $patientsCollection->flatMap(fn($p) => [$p->phc_worker_id, ...((array) $p->supplementary_phc_workers)])
            ->filter()
            ->unique()
            ->values();

        $therapistIds = $patientsCollection->flatMap(fn($p) => [$p->therapist_id, ...((array) $p->secondary_therapists)])
            ->filter()
            ->unique()
            ->values();

        $phcWorkersResponse = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/phc-workers/by-ids', [
                'ids' => json_encode($phcWorkerIds),
                'user_type' => 'phc_service_admin',
            ])
            ->json('data', []);

        $therapistResponse = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-ids', [
                'ids' => json_encode($therapistIds),
                'user_type' => 'clinic_admin',
            ])
            ->json('data', []);

        $phcWorkers = collect($phcWorkersResponse)->keyBy('id');
        $therapists = collect($therapistResponse)->keyBy('id');

        $therapistUnreadAppointmentCountByPatient = Appointment::where('therapist_id', $user->therapist_user_id)
            ->whereIn('patient_status', [
                Appointment::STATUS_CANCELLED,
                Appointment::STATUS_REJECTED,
                Appointment::STATUS_ACCEPTED
            ])
            ->where('unread', true)
            ->selectRaw('patient_id, COUNT(*) as total')
            ->groupBy('patient_id')
            ->get()
            ->keyBy('patient_id');

        // Fetched once so each referred_by name doesn't trigger its own request to admin service.
        $translations = TranslationHelper::getTranslations($user->language_id);

        $mapped = collect($patientsCollection)->map(function ($patient) use ($phcWorkers, $therapists, $therapistUnreadAppointmentCountByPatient, $user, $translations) {
            $leadPhcWorker = $phcWorkers[$patient->phc_worker_id ?? ''] ?? null;
            $leadTherapist = $therapists[$patient->therapist_id ?? ''] ?? null;
            $leadPhcWorkerData = [];
            $leadTherapistData = [];

            if ($leadPhcWorker) {
                $leadPhcWorkerData[] =  [
                    'id' => $leadPhcWorker['id'],
                    'first_name' => $leadPhcWorker['first_name'],
                    'last_name'  => $leadPhcWorker['last_name'],
                    'type'      => 'lead',
                ];
            }

            if ($leadTherapist) {
                $leadTherapistData[] =  [
                    'id' => $leadTherapist['id'],
                    'first_name' => $leadTherapist['first_name'],
                    'last_name'  => $leadTherapist['last_name'],
                    'type'      => 'lead',
                ];
            }

            $supplementaryPhcWorkerIds = (array) ($patient->supplementary_phc_workers ?? []);
            $supplementaryTherapistIds = (array) ($patient->secondary_therapists ?? []);

            $supplementaryPhcWorkers = collect($supplementaryPhcWorkerIds)
                ->map(fn($id) => $phcWorkers[$id] ?? null)
                ->filter()
                ->map(fn($phcWorker) => [
                    'id' => $phcWorker['id'],
                    'first_name' => $phcWorker['first_name'],
                    'last_name'  => $phcWorker['last_name'],
                    'type'      => 'supplementary',
                ])
                ->toArray();

            $supplementaryTherapists = collect($supplementaryTherapistIds)
                ->map(fn($id) => $therapists[$id] ?? null)
                ->filter()
                ->map(fn($therapist) => [
                    'id' => $therapist['id'],
                    'first_name' => $therapist['first_name'],
                    'last_name'  => $therapist['last_name'],
                    'type'      => 'supplementary',
                ])
                ->toArray();

            $patient->referral_therapists = array_merge($leadTherapistData, $supplementaryTherapists);
            $patient->lead_and_supplementary_phc_workers = array_merge($leadPhcWorkerData, $supplementaryPhcWorkers);
            $patient->lead_and_supplementary_therapists = array_merge($leadTherapistData, $supplementaryTherapists);

            $patient->referred_by = $leadPhcWorker
                ? UserHelper::getFullName($leadPhcWorker['last_name'], $leadPhcWorker['first_name'], $user->language_id, $translations)
                : null;

            $patient->unread_appointments_count = $therapistUnreadAppointmentCountByPatient[$patient->id]?->total ?? 0;

            return $patient;
        });

        return ['success' => true, 'data' => PatientListResource::collection($mapped), 'info' => $info];
    }

    public function listForChatroom()
    {
        $user = Auth::user();
        $query = User::where('enabled', true);

        if ($user->user_type === User::GROUP_PHC_WORKER) {
            $query->where(function ($query) use ($user) {
                $query->where('phc_worker_id', $user->therapist_user_id)->orWhereJsonContains('supplementary_phc_workers', $user->therapist_user_id);
            });
        } else {
            $query->where(function ($query) use ($user) {
                $query->where('therapist_id', $user->therapist_user_id)->orWhereJsonContains('secondary_therapists', $user->therapist_user_id);
            });
        }

        return ['success' => true, 'data' => UserChatResource::collection($query->get())];
    }

    /**
     * @param Request $request
     * @return array|void
     * @throws \Exception
     */
    #[OA\Operation\Post(
        path: '/api/patient',
        tags: ['Patient'],
        summary: 'Create patient',
        operationId: 'createPatient',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'therapist_identity',
                in: 'query',
                description: 'Therapist identity',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'phone',
                in: 'query',
                description: 'Phone',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'dial_code',
                in: 'query',
                description: 'Dial code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'gender',
                in: 'query',
                description: 'Gender',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'clinic_identity',
                in: 'query',
                description: 'Clinic identity',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'date_of_birth',
                in: 'query',
                description: 'Date of birth',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date(dd/mm/yyyy)'),
            ),
            new OA\Parameter(
                name: 'note',
                in: 'query',
                description: 'Note',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'secondary_therapist[]',
                in: 'query',
                description: 'Secondary therapist ids',
                required: false,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function store(StorePatientRequest $request)
    {
        try {
            $result = app(PhoneHelper::class)->withPhoneLock(
                $request->input('phone'),
                fn () => $this->createPatient($request)
            );
        } catch (PhoneServiceException $e) {
            Log::error('Cannot check the phone of a new patient', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'error_message.user_add'], 503);
        }

        if (!$result instanceof User) {
            return $result;
        }

        // The patient is saved: a failure from here on must not report the patient as not created.
        $this->linkToTherapists(
            $result,
            Auth::user()->therapist_user_id,
            $request->input('secondary_therapists') ?: $request->input('supplementary_phc_workers') ?: []
        );

        return ['success' => true, 'message' => 'success_message.user_add', 'data' => new PatientResource($result)];
    }

    /**
     * Creates the patient with their phone in the phone service and their chat user and room, or none of them.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \App\Models\User|\Illuminate\Http\JsonResponse The patient, or why they were not created.
     *
     * @throws \App\Exceptions\PhoneServiceException When another service cannot tell whether the phone is taken.
     */
    private function createPatient(Request $request)
    {
        $data = $request->all();
        $authUser = Auth::user();
        $dateOfBirth = $this->parseDateOfBirth($data['date_of_birth'] ?? null);

        if (app(PhoneHelper::class)->isTakenByAnotherPatient($request, $data['phone'])) {
            return response()->json(['success' => false, 'message' => 'error_message.phone_exists'], 409);
        }

        try {
            $organization = app(PhoneHelper::class)->getOrganization();
        } catch (PhoneServiceException $e) {
            Log::error('Cannot get the organization of a new patient', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'error_message.organization_not_found'], 503);
        }

        DB::beginTransaction();
        $user = User::create([
            'therapist_id' => $authUser->user_type === User::GROUP_THERAPIST ? $authUser->therapist_user_id : null,
            'phone' => $data['phone'],
            'dial_code' => $data['dial_code'] ?? null,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'country_id' => $authUser->country_id,
            'gender' => $data['gender'],
            'clinic_id' => $authUser->clinic_id ?: null,
            'date_of_birth' => $dateOfBirth,
            'note' => $data['note'] ?? null,
            'secondary_therapists' => [],
            'enabled' => true,
            'location' => $data['location'],
            'region_id' => $authUser?->region_id,
            'province_id' => $authUser?->province_id,
            'phc_service_id' => $authUser->phc_service_id ?: null,
            'phc_worker_id' => $authUser->user_type === User::GROUP_PHC_WORKER ? $authUser->therapist_user_id : null,
            'supplementary_phc_workers' => [],
        ]);

        // The patient app finds the patient by their phone in the phone service: they cannot sign in without it.
        try {
            app(PhoneHelper::class)->addToPhoneService($user, $data['phone'], $organization);
        } catch (PhoneServiceException $e) {
            DB::rollBack();
            Log::error('Cannot add a new patient to the phone service', ['error' => $e->getMessage()]);
            // It may have been added all the same, when the answer timed out.
            $this->releasePhone($data['phone']);
            return response()->json(['success' => false, 'message' => 'error_message.user_add'], 503);
        }

        $chatUserId = null;

        try {
            $identity = $this->buildIdentity($user, $organization, ($data['clinic_identity'] ?? '') ?: ($data['phc_service_identity'] ?? ''));

            // Create chat user.
            $updateData = $this->createChatUser($identity, $data['last_name'] . ' ' . $data['first_name']);
            $chatUserId = $updateData['chat_user_id'];

            // Create chat room.
            $chatRoomId = RocketChatHelper::createChatRoom($authUser->therapist_user_id, $identity);

            $updateData['identity'] = $identity;
            $updateData['chat_rooms'] = [$chatRoomId];

            $user->fill($updateData);
            $user->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Cannot create a new patient', ['error' => $e->getMessage()]);
            $this->undoCreate($data['phone'], $chatUserId);

            return response()->json(['success' => false, 'message' => 'error_message.user_add'], 503);
        }

        return $user;
    }

    /**
     * The unique identity of a patient, also their chat username.
     *
     * @param \App\Models\User $user
     * @param array $organization
     * @param string $placeIdentity Of the clinic or PHC service
     *
     * @return string
     */
    private function buildIdentity(User $user, array $organization, string $placeIdentity): string
    {
        return 'P' . str_pad($organization['id'], 4, '0', STR_PAD_LEFT) . $placeIdentity .
            str_pad($user->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @param string|null $dateOfBirth As d/m/Y
     *
     * @return string|null
     */
    private function parseDateOfBirth(?string $dateOfBirth): ?string
    {
        return $dateOfBirth
            ? Carbon::createFromFormat('d/m/Y', $dateOfBirth)->format(config('settings.defaultTimestampFormat'))
            : null;
    }

    /**
     * Adds the chat room of a new patient to their lead and invites the supplementary therapists/PHC workers.
     *
     * @param \App\Models\User $user
     * @param int $leadId
     * @param array $supplementaryIds
     *
     * @return void
     */
    private function linkToTherapists(User $user, $leadId, array $supplementaryIds): void
    {
        try {
            TherapistServiceHelper::AddNewChatRoom(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE), $user->chat_rooms[0], $leadId);
        } catch (\Throwable $e) {
            Log::error('Cannot add the chat room of a new patient to their lead', [
                'patient_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->inviteSupplementary($user, $supplementaryIds, [
            'clinic_id' => $user->clinic_id ?: null,
            'phc_service_id' => $user->phc_service_id ?: null,
            'from_therapist_id' => $user->therapist_id ?: $user->phc_worker_id,
        ]);
    }

    /**
     * Invites therapists/PHC workers to the patient and notifies them. Call it once the patient is saved: failures are
     * only logged.
     *
     * @param \App\Models\User $user
     * @param array $ids
     * @param array $from Who invites them: `from_therapist_id` and their `clinic_id` and/or `phc_service_id`.
     *
     * @return void
     */
    private function inviteSupplementary(User $user, array $ids, array $from): void
    {
        if (!$ids) {
            return;
        }

        foreach ($ids as $id) {
            try {
                Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                    ->post(env('THERAPIST_SERVICE_URL') . '/transfer', [
                        ...$from,
                        'patient_id' => $user->id,
                        'to_therapist_id' => $id,
                        'therapist_type' => 'supplementary',
                        'status' => 'invited',
                    ])
                    ->throw();
            } catch (\Throwable $e) {
                Log::error('Cannot invite a supplementary therapist or PHC worker', [
                    'patient_id' => $user->id,
                    'therapist_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        NotifyNewPatient::dispatch($user, array_values($ids));
    }

    /**
     * Removes what a create that failed left in the other services. Call it after the rollback.
     *
     * @param string $phone
     * @param string|null $chatUserId
     *
     * @return void
     */
    private function undoCreate(string $phone, ?string $chatUserId): void
    {
        $this->releasePhone($phone);

        if (!$chatUserId) {
            return;
        }

        try {
            RocketChatHelper::deleteUser($chatUserId);
        } catch (\Throwable $e) {
            Log::error('Cannot remove the chat user of a patient whose create failed', [
                'chat_user_id' => $chatUserId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Takes the phone of a patient whose create failed out of the phone service: it would otherwise stay taken.
     *
     * @param string $phone
     *
     * @return void
     */
    private function releasePhone(string $phone): void
    {
        try {
            // Another request may have created a patient with it meanwhile: the phone is theirs.
            if (app(PhoneHelper::class)->countInThisService($phone) === 0) {
                app(PhoneHelper::class)->removeFromPhoneService($phone);
            }
        } catch (\Throwable $e) {
            Log::error('Cannot remove the phone of a patient whose create failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param int $id
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/patient/{id}',
        tags: ['Patient'],
        summary: 'Update patient',
        operationId: 'updatePatient',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'phone',
                in: 'query',
                description: 'Phone',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'dial_code',
                in: 'query',
                description: 'Dial code',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'gender',
                in: 'query',
                description: 'Gender',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'date_of_birth',
                in: 'query',
                description: 'Date of birth',
                required: false,
                schema: new OA\Schema(type: 'string', format: 'date(dd/mm/yyyy)'),
            ),
            new OA\Parameter(
                name: 'note',
                in: 'query',
                description: 'Note',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'secondary_therapist[]',
                in: 'query',
                description: 'Secondary therapist ids',
                required: false,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function update(UpdatePatientRequest $request, $id)
    {
        try {
            $user = User::findOrFail($id);
            $isPatient = Auth::user()->email !== env('KEYCLOAK_BACKEND_USERNAME');
            $data = $isPatient ? $request->only(self::PATIENT_EDITABLE_FIELDS) : $request->all();
            $save = fn () => $this->updatePatient($request, $user, $data);

            return isset($data['phone'])
                ? app(PhoneHelper::class)->withPhoneLock($data['phone'], $save)
                : $save();
        } catch (PhoneServiceException $e) {
            Log::error('Cannot change the phone of a patient', ['patient_id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'error_message.user_update'], 503);
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'error_message.user_update'], 404);
        } catch (\Throwable $e) {
            Log::error('Cannot update a patient', ['patient_id' => $id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'error_message.user_update'], 500);
        }
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\User $user
     * @param array $data What the caller may change.
     *
     * @return array|\Illuminate\Http\JsonResponse
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    private function updatePatient(Request $request, User $user, array $data)
    {
        if (isset($data['phone']) && app(PhoneHelper::class)->isTakenByAnotherPatient($request, $data['phone'], $user->id)) {
            return response()->json(['success' => false, 'message' => 'error_message.phone_exists'], 409);
        }

        $dataUpdate = [
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'gender' => $data['gender'],
            'date_of_birth' => $this->parseDateOfBirth($data['date_of_birth'] ?? null),
            'chat_rooms' => $user->chat_rooms,
        ];

        foreach (['location', 'dial_code', 'phone', 'language_id'] as $field) {
            if (isset($data[$field])) {
                $dataUpdate[$field] = $data[$field];
            }
        }

        // Null when the note is cleared.
        if (array_key_exists('note', $data)) {
            $dataUpdate['note'] = $data['note'];
        }

        // New members are only invited: they are added when they accept. Removals apply right away.
        $newIds = [];
        $removedIds = [];
        foreach (['secondary_therapists', 'supplementary_phc_workers'] as $field) {
            $currentIds = $user->$field ?? [];
            $ids = $data[$field] ?? $currentIds;
            $newIds[$field] = array_diff($ids, $currentIds);
            $removedIds[$field] = array_diff($currentIds, $ids);

            if (isset($data[$field])) {
                $dataUpdate[$field] = array_values(array_intersect($currentIds, $ids));
            }
        }

        // The phone moves last, in another service: when that fails, nothing here is changed either.
        DB::transaction(function () use ($user, $dataUpdate, $removedIds) {
            $this->handOverToLead($user, $removedIds['secondary_therapists'], $user->therapist_id);
            $this->handOverToLead($user, $removedIds['supplementary_phc_workers'], $user->phc_worker_id);
            app(PhoneHelper::class)->updatePatient($user, $dataUpdate);
        });

        $this->inviteSupplementary($user, $newIds['secondary_therapists'], [
            'clinic_id' => $user->clinic_id,
            'from_therapist_id' => $user->therapist_id,
        ]);
        $this->inviteSupplementary($user, $newIds['supplementary_phc_workers'], [
            'phc_service_id' => $user->phc_service_id,
            'from_therapist_id' => $user->phc_worker_id,
        ]);

        return ['success' => true, 'message' => 'success_message.user_update'];
    }

    /**
     * Hand over all treatment plans, assistive technologies and upcoming appointments
     * created by removed supplementary therapists/PHC workers to the lead.
     *
     * @param \App\Models\User $user
     * @param array $removedIds
     * @param int|null $leadId
     * @return void
     */
    private function handOverToLead(User $user, array $removedIds, $leadId)
    {
        if (empty($removedIds) || !$leadId) {
            return;
        }

        // Activities added by the removed members in any of this patient's treatment plans (incl. the lead's).
        Activity::whereIn('treatment_plan_id', $user->treatmentPlans()->select('id'))
            ->whereIn('created_by', $removedIds)
            ->get()
            ->each(fn ($activity) => $activity->update(['created_by' => $leadId]));
        $user->treatmentPlans()
            ->whereIn('created_by', $removedIds)
            ->get()
            ->each(fn ($treatmentPlan) => $treatmentPlan->update(['created_by' => $leadId]));

        AssistiveTechnology::where('patient_id', $user->id)
            ->whereIn('therapist_id', $removedIds)
            ->get()
            ->each(fn ($assistiveTechnology) => $assistiveTechnology->update(['therapist_id' => $leadId]));
        Appointment::where('patient_id', $user->id)
            ->whereIn('therapist_id', $removedIds)
            ->where('end_date', '>=', Carbon::now())
            ->get()
            ->each(fn ($appointment) => $appointment->update(['therapist_id' => $leadId]));
    }

    /**
     * @param string $username
     * @param string $name
     * @return array
     * @throws \Exception
     */
    private function createChatUser($username, $name)
    {
        $password = bin2hex(random_bytes(16));
        $chatUser = [
            'name' => $name,
            'email' => $username . '@hi.org',
            'username' => $username,
            'password' => $password,
            'joinDefaultChannels' => false,
            'verified' => true,
            'active' => false
        ];
        $chatUserId = RocketChatHelper::createUser($chatUser);
        if (is_null($chatUserId)) {
            throw new \Exception('error_message.create_chat_user');
        }
        return [
            'chat_user_id' => $chatUserId,
            'chat_password' => CryptHelper::encrypt($password)
        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    #[OA\Operation\Get(
        path: '/api/patient/list/by-therapist-ids',
        tags: ['Patient'],
        summary: 'Patient list by therapist ids',
        operationId: 'patientListByTherapistIds',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'therapist_ids[]',
                in: 'query',
                description: 'Therapist ids',
                required: true,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getByTherapistIds(Request $request)
    {
        $therapistIds = $request->input('therapist_ids', []);
        $patients = User::whereIn('therapist_id', $therapistIds)->get();
        return PatientListResource::collection($patients);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    #[OA\Operation\Get(
        path: '/api/patient/list/by-phc-worker-ids',
        tags: ['Patient'],
        summary: 'Patient list by PHC worker ids',
        operationId: 'patientListByPhcWorkerIds',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'phc_worker_ids[]',
                in: 'query',
                description: 'PHC worker ids',
                required: true,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getByPhcWorkerIds(Request $request)
    {
        $phcWorkerIds = $request->input('phc_worker_ids', []);

        $patients = User::whereIn('phc_worker_id', $phcWorkerIds)->get();

        return response()->json(['data' => PatientListResource::collection($patients)]);
    }


    /**
     * @param $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTherapistIdsByPhcWorkerId(int $id)
    {
        // Get therapist IDs where PHC worker is a main PHC worker
        $allTherapists = User::where('phc_worker_id', $id)
            ->whereNotNull('therapist_id')
            ->select('therapist_id', 'secondary_therapists')
            ->get()
            ->flatMap(fn($user) => [$user->therapist_id, ...Arr::wrap($user->secondary_therapists)]);

        // Get therapist IDs where PHC worker is a supplementary PHC worker
        $mainTherapists = User::whereJsonContains('supplementary_phc_workers', $id)
            ->whereNotNull('therapist_id')
            ->pluck('therapist_id');

        // Merge and remove duplicates
        $therapistIds = $allTherapists->merge($mainTherapists)->unique()->values()->toArray();

        return response()->json([
            'success' => true,
            'data' => $therapistIds,
        ]);
    }

    /**
     * @param $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function getPhcWorkerIdsByTherapistId(int $id)
    {

        // Get PHC worker IDs where therapist is a main therapist
        $allPhcWorkers = User::where('therapist_id', $id)
            ->whereNotNull('phc_worker_id')
            ->select('phc_worker_id', 'supplementary_phc_workers')
            ->get()
            ->flatMap(fn($user) => [$user->phc_worker_id, ...Arr::wrap($user->supplementary_phc_workers)]);

        // Get PHC worker IDs where therapist is a supplementary therapist
        $mainPhcWorkers = User::whereJsonContains('secondary_therapists', $id)
            ->whereNotNull('phc_worker_id')
            ->pluck('phc_worker_id');

        // Merge and remove duplicates
        $phcWorkerIds = $allPhcWorkers->merge($mainPhcWorkers)->unique()->values()->toArray();

        return response()->json([
            'success' => true,
            'data' => $phcWorkerIds,
        ]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/patient/list/by-therapist-id',
        tags: ['Patient'],
        summary: 'Patient list by therapist id',
        operationId: 'patientListByTherapistId',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'therapist_id',
                in: 'query',
                description: 'Therapist id',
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
    public function getByTherapistId(Request $request)
    {
        $data = $request->all();
        $query = User::where('therapist_id', $data['therapist_id']);
        if (isset($data['enabled'])) {
            $query->where('enabled', $data['enabled']);
        }
        $patients = $query->get();
        return ['success' => true, 'data' => PatientList2Resource::collection($patients)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getPatientForTherapistRemove(Request $request)
    {
        $therapistId = $request->input('therapist_id');

        $query = User::query();

        if ($therapistId) {
            $query->where('therapist_id', $therapistId)->orWhereJsonContains('secondary_therapists', $therapistId);
        }

        $patients = $query->get();

        return ['success' => true, 'data' => PatientForTherapistRemoveResource::collection($patients)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getPatientOfRemovePhcWorker(Request $request)
    {
        $phcWorkerId = $request->input('phc_worker_id');

        $patients = User::where('phc_worker_id', $phcWorkerId)->orWhereJsonContains('supplementary_phc_workers', $phcWorkerId)->get();

        return ['success' => true, 'data' => PatientOfRemovePhcWorkerResource::collection($patients)];
    }

    /**
     * @param Request $request
     * @param \App\Models\User $user
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/patient/activateDeactivateAccount/{user}',
        tags: ['Patient'],
        summary: 'Activate deactivate patient account',
        operationId: 'patientActivateDeactivateAccount',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                description: 'User id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'enabled',
                in: 'query',
                description: 'Enabled',
                required: true,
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
    public function activateDeactivateAccount(Request $request, $id)
    {
        $user = User::findOrFail($id);
        $enabled = $request->boolean('enabled');
        $user->update(['enabled' => $enabled]);

        return ['success' => true, 'message' => 'success_message.activate_deactivate_account', 'enabled' => $enabled];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param $id
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Post(
        path: '/api/patient/deleteAccount/{user}',
        tags: ['Patient'],
        summary: 'Delete user account',
        operationId: 'deleteUserAccount',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                description: 'User id',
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
    public function deleteAccount(Request $request, $id)
    {
        $user = User::withTrashed()->findOrFail($id);
        $hardDelete = $request->boolean('hard_delete');

        // Remove all active requests of patient transfer
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->delete(env('THERAPIST_SERVICE_URL') . '/transfer/delete/by-patient', [
                'patient_id' => $user->id,
            ]);

        if ($response->failed()) {
            return response()->json([
                'success' => false,
                'message' => 'fail_message.patient_transfer_delete',
                'status' => $response->status(),
                'error' => $response->json() ?? $response->body(),
            ], $response->status());
        }

        // Delete phone in phone service.
        $response = Http::get(env('PHONE_SERVICE_URL') . '/get-phone-by-org', [
            'sub_domain' => env('APP_NAME'),
            'phone' => $user->phone,
        ]);

        if ($response->failed()) {
            return response()->json([
                'success' => false,
                'message' => 'fail_message.patient_phone_delete',
                'status' => $response->status(),
                'error' => $response->json() ?? $response->body(),
            ], $response->status());
        }

        if (!empty($response['data']) && $response->successful()) {
            $phone = $response->json()['data'];
            Http::delete(env('PHONE_SERVICE_URL') . '/phone/' . $phone['id']);
        }

        if ($hardDelete) {
            $user->forceDelete();
        } else {
            $this->obfuscatedUserData($user);
            $user->referrals()->delete();
            $user->delete();
        }

        return ['success' => true, 'message' => 'success_message.deleted_account'];
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteByClinicId(Request $request)
    {
        $clinicId = $request->input('clinic_id');
        $users = User::where('clinic_id', $clinicId)->get();
        if (count($users) > 0) {
            foreach ($users as $user) {
                $this->obfuscatedUserData($user);
                $user->delete();
            }
        }

        // Remove phone numbers from phone service.
        Http::post(env('PHONE_SERVICE_URL') . '/phone/delete/by-clinic', [
            'clinic_id' => $clinicId,
        ]);

        return ['success' => true, 'message' => 'success_message.deleted_account'];
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteByTherapistId(Request $request)
    {
        $therapistId = $request->input('therapist_id');
        $hardDelete = $request->boolean('hard_delete');

        $users = User::where('therapist_id', $therapistId)->get();

        if (count($users) > 0) {
            foreach ($users as $user) {
                // Delete phone in phone service.
                $response = Http::get(env('PHONE_SERVICE_URL') . '/get-phone-by-org', [
                    'sub_domain' => env('APP_NAME'),
                    'phone' => $user->phone,
                ]);

                if (!empty($response['data']) && $response->successful()) {
                    $phone = $response->json()['data'];
                    Http::delete(env('PHONE_SERVICE_URL') . '/phone/' . $phone['id']);
                }

                $this->obfuscatedUserData($user);

                if ($hardDelete) {
                    $user->forceDelete();
                } else {
                    $user->delete();
                }
            }
        }

        return ['success' => true, 'message' => 'success_message.deleted_account'];
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteByPhcWorkerId(Request $request)
    {
        $phcWorkerId = $request->input('phc_worker_id');
        $hardDelete = $request->boolean('hard_delete');

        $users = User::where('phc_worker_id', $phcWorkerId)->get();

        if (count($users) > 0) {
            foreach ($users as $user) {
                // Delete phone in phone service.
                $response = Http::get(env('PHONE_SERVICE_URL') . '/get-phone-by-org', [
                    'sub_domain' => env('APP_NAME'),
                    'phone' => $user->phone,
                ]);

                if (!empty($response['data']) && $response->successful()) {
                    $phone = $response->json()['data'];
                    Http::delete(env('PHONE_SERVICE_URL') . '/phone/' . $phone['id']);
                }

                $this->obfuscatedUserData($user);

                if ($hardDelete) {
                    $user->forceDelete();
                } else {
                    $user->delete();
                }
            }
        }

        return ['success' => true, 'message' => 'success_message.deleted_account'];
    }

    /**
     * @param Request $request
     * @param User $user
     * @return array
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function transferToTherapist(Request $request, User $user)
    {
        $therapistId = $request->input('therapist_id');
        $oldTherapistChatRooms = $request->input('chat_rooms');
        $newTherapistChatRooms = $request->input('new_chat_rooms');
        $authUserType = $request->input('auth_user_type');
        $chatRooms = $user->chat_rooms;
        $isGlobalAdmin = Auth::user()->user_type === User::GROUP_ORGANIZATION_ADMIN || Auth::user()->user_type === User::ADMIN_GROUP_COUNTRY_ADMIN || Auth::user()->user_type === User::GROUP_REGIONAL_ADMIN || Auth::user()->user_type === User::GROUP_PHC_SERVICE_ADMIN;

        if ($request->input('therapist_type') === 'supplementary') {
            if ($user->phc_worker_id && $authUserType === User::GROUP_PHC_WORKER) {
                $updateData['supplementary_phc_workers'] = array_unique(array_merge($user->supplementary_phc_workers ?? [], [$therapistId]));
            } else {
                $updateData['secondary_therapists'] = array_unique(array_merge($user->secondary_therapists ?? [], [$therapistId]));
            }

            $chatRoomId = RocketChatHelper::createChatRoom($therapistId, $user->identity);
            TherapistServiceHelper::AddNewChatRoom(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE), $chatRoomId, $therapistId);

            $updateData['chat_rooms'] = array_values(array_unique(array_merge($chatRooms, [$chatRoomId])));
        } else {
            // Remove chat room of previous therapist.
            $intersectChatRooms = array_intersect($oldTherapistChatRooms ?? [], $chatRooms ?? []);
            if (($key = array_search(reset($intersectChatRooms), $chatRooms)) !== false) {
                unset($chatRooms[$key]);
            }

            // Remove secondary therapists if transfered therapist.
            $secondaryTherapists = $user->phc_worker_id && ($authUserType === User::GROUP_PHC_WORKER || $isGlobalAdmin) ? $user->supplementary_phc_workers : $user->secondary_therapists;
            if (($key = array_search($therapistId, $secondaryTherapists)) !== false) {
                unset($secondaryTherapists[$key]);
            }

            // Hand over the previous owner's treatment plans, assistive technologies
            // and upcoming appointments for this patient (items created by others stay untouched).
            $previousOwnerId = $user->phc_worker_id && ($authUserType === User::GROUP_PHC_WORKER || $isGlobalAdmin) ? $user->phc_worker_id : $user->therapist_id;
            // Activities added by the previous owner in any of this patient's treatment plans.
            Activity::whereIn('treatment_plan_id', $user->treatmentPlans()->select('id'))
                ->where('created_by', $previousOwnerId)
                ->get()
                ->each(fn ($activity) => $activity->update(['created_by' => $therapistId]));
            $user->treatmentPlans()
                ->where('created_by', $previousOwnerId)
                ->get()
                ->each(fn ($treatmentPlan) => $treatmentPlan->update(['created_by' => $therapistId]));

            AssistiveTechnology::where('patient_id', $user->id)
                ->where('therapist_id', $previousOwnerId)
                ->get()
                ->each(fn ($assistiveTechnology) => $assistiveTechnology->update(['therapist_id' => $therapistId]));
            Appointment::where('patient_id', $user->id)
                ->where('therapist_id', $previousOwnerId)
                ->where('end_date', '>=', Carbon::now())
                ->get()
                ->each(fn ($appointment) => $appointment->update(['therapist_id' => $therapistId]));

            // Check if chat rooms of new therapist exist.
            $chatRoomOfNewTherapists = array_intersect($newTherapistChatRooms ?? [], $chatRooms ?? []);
            if (!$chatRoomOfNewTherapists) {
                // Create chat room for new therapist and patient.
                $chatRoomId = RocketChatHelper::createChatRoom($therapistId, $user->identity);
                TherapistServiceHelper::AddNewChatRoom(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE), $chatRoomId, $therapistId);
                $newChatRooms = array_merge($chatRooms, [$chatRoomId]);
            } else {
                $newChatRooms = $chatRooms;
            }

            // Update user chatrooms.
            $updateData['chat_rooms'] = array_values(array_unique($newChatRooms));
            if ($user->phc_worker_id && ($authUserType === User::GROUP_PHC_WORKER || $isGlobalAdmin)) {
                $updateData['phc_worker_id'] = $therapistId;
                $updateData['supplementary_phc_workers'] = $secondaryTherapists;
            } else {
                $updateData['therapist_id'] = $therapistId;
                $updateData['secondary_therapists'] = $secondaryTherapists;
            }
        }

        $user->update($updateData);
        $user->save();

        if ($request->input('therapist_type') === 'lead') {
            // Remove all active requests of patient transfer
            Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                ->delete(env('THERAPIST_SERVICE_URL') . '/transfer/delete/by-patient', [
                    'patient_id' => $user->id,
                ]);
        }

        return ['success' => true, 'message' => 'success_message.transfered_account'];
    }

    /**
     * @return array
     * @throws \Exception
     */
    public function delete()
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $phone = (string) $user->phone;

        // The phone service goes first, and nothing is deleted when it can't be reached, so the patient can try again:
        // deleting the account first would leave the number there for good, with nothing left to remove it by.
        try {
            app(PhoneHelper::class)->removeFromPhoneService($phone);
        } catch (PhoneServiceException $e) {
            Log::error('Cannot remove the phone of a patient deleting their account', [
                'patient_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'fail_message.patient_phone_delete'], 503);
        }

        // Health workers would otherwise still see this patient's transfer requests, which nobody can answer any more
        if (!$this->deleteTransfersOf($user)) {
            $this->givePhoneBack($user, $phone);
            return response()->json(['success' => false, 'message' => 'fail_message.patient_transfer_delete'], 503);
        }

        try {
            DB::transaction(function () use ($user) {
                $this->obfuscatedUserData($user);
                $user->referrals()->delete();
                $user->delete();
            });
        } catch (\Throwable $e) {
            $this->givePhoneBack($user, $phone);
            throw $e;
        }

        return ['success' => true, 'message' => 'success_message.deleted_account'];
    }

    /**
     * Removes the patient's transfers in the therapist service.
     *
     * @param \App\Models\User $user
     *
     * @return bool Whether the therapist service removed them.
     */
    private function deleteTransfersOf(User $user): bool
    {
        try {
            $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                ->timeout(PhoneHelper::TIMEOUT_SECONDS)
                ->delete(env('THERAPIST_SERVICE_URL') . '/transfer/delete/by-patient', ['patient_id' => $user->id]);
        } catch (ConnectionException $e) {
            Log::error('Cannot remove the transfers of a patient deleting their account', [
                'patient_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }

        if (!$response->successful()) {
            Log::error('Cannot remove the transfers of a patient deleting their account', [
                'patient_id' => $user->id,
                'status' => $response->status(),
            ]);
            return false;
        }

        return true;
    }

    /**
     * The patient's delete failed after their phone left the phone service: the account is still there, and they
     * couldn't sign in to it without the phone. Moving a phone that isn't in the phone service adds it.
     *
     * @param \App\Models\User $user
     * @param string $phone
     *
     * @return void
     */
    private function givePhoneBack(User $user, string $phone): void
    {
        if ($phone === '') {
            return;
        }

        try {
            app(PhoneHelper::class)->moveInPhoneService($user, $phone, $phone);
        } catch (PhoneServiceException $e) {
            Log::error('Cannot give the phone service back the phone of a patient whose delete failed', [
                'patient_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param \App\Models\User $user
     *
     * @return void
     */
    private function obfuscatedUserData(User $user)
    {
        $user->update([
            'first_name' => '',
            'last_name' => '',
            'phone' => '',
        ]);
    }

    public function transfer(Request $request)
    {
        $this->validate($request, [
            'patient_id' => 'required|exists:users,id',
            'therapist_id' => 'required',
            'therapist_type' => 'required|in:lead,supplementary',
        ]);

        $user = User::find($request->input('patient_id'));

        if ($request->input('therapist_type') === 'lead') {
            $user->update(['therapist_id' => $request->input('therapist_id')]);
        }

        return ['success' => true, 'message' => 'success_message.transfer_accept'];
    }

    /**
     * The signed-in patient's profile, as the login returns it. The app reads its care team from it (the chat rooms it
     * lists), which changes while the patient stays signed in, e.g. when a supplementary health worker is assigned.
     *
     * @return array
     */
    public function getProfile()
    {
        return ['success' => true, 'data' => new ProfileResource(Auth::user())];
    }

    /**
     * For installed app versions, which wait for the whole zip. Newer ones use PatientDataExportController.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
     * @throws \Throwable
     */
    public function export(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        // A file of its own per request: with one name per user, two exports at once (a retry, a second device)
        // overwrote each other, and the first to finish deleted the file the other was still sending.
        $fileName = tempnam(storage_path('app'), 'patient_data_');

        if ($fileName === false) {
            Log::error('Patient export: could not create the zip file for user ' . $user->id);

            return response()->json(['success' => false, 'message' => 'error.message.internal.server'], 500);
        }

        (new PatientDataZip($user, PatientExportHelper::timezone($request->input('timezone'))))->writeTo($fileName);

        return response()->download($fileName, PatientDataZip::name($user) . '.zip')->deleteFileAfterSend();
    }

    /**
     * @param Request $request
     * @return array
     */
    public function deleteChatRoomById(Request $request)
    {
        $chatRoomId = $request->input('chat_room_id');
        $patientId = $request->input('patient_id');

        $patient = User::where('id', $patientId)->first();
        $chatRooms = $patient['chat_rooms'];
        if (($key = array_search($chatRoomId, $chatRooms)) !== false) {
            unset($chatRooms[$key]);
        }

        $updateData['chat_rooms'] = $chatRooms;
        $patient->fill($updateData);
        $patient->save();

        return ['success' => true, 'message' => 'success_message.deleted_chat_rooms'];
    }

    /**
     * Counts the other patients of this service with the phone. With `everywhere`, it answers 1 when the phone is
     * taken in any patient service or organization, and patientId is of this service.
     *
     * @param Request $request
     * @return int|\Illuminate\Http\JsonResponse
     */
    public function getPatientByPhone(Request $request)
    {
        $phone = (string) $request->input('phone');
        $patientId = $request->input('patientId') ? (int) $request->input('patientId') : null;

        if (!$request->boolean('everywhere')) {
            return app(PhoneHelper::class)->countInThisService($phone, $patientId);
        }

        try {
            return app(PhoneHelper::class)->isTakenByAnotherPatient($request, $phone, $patientId) ? 1 : 0;
        } catch (PhoneServiceException $e) {
            Log::error('Cannot check the phone of a patient', ['error' => $e->getMessage()]);
            return response()->json(['success' => false], 503);
        }
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getPatientAchievements(Request $request)
    {
        $user = Auth::user();

        $achievements = array(
            [
                'title' => 'achievement.tasks.bronze.title',
                'subtitle' => 'achievement.tasks.bronze.subtitle',
                'icon' => '/achievement/get-badge-icon/daily-task-bronze-badge.png',
                'obtained' => $user->daily_tasks >= User::BRONZE_DAILY_TASKS,
                'max_streak_number' => User::BRONZE_DAILY_TASKS,
                'init_streak_number' => $user->init_daily_tasks,
            ],
            [
                'title' => 'achievement.tasks.silver.title',
                'subtitle' => 'achievement.tasks.silver.subtitle',
                'icon' => '/achievement/get-badge-icon/daily-task-silver-badge.png',
                'obtained' => $user->daily_tasks >= User::SILVER_DAILY_TASKS,
                'max_streak_number' => User::SILVER_DAILY_TASKS,
                'init_streak_number' => $user->init_daily_tasks,
            ],
            [
                'title' => 'achievement.tasks.gold.title',
                'subtitle' => 'achievement.tasks.gold.subtitle',
                'icon' => '/achievement/get-badge-icon/daily-task-gold-badge.png',
                'obtained' => $user->daily_tasks >= User::GOLD_DAILY_TASKS,
                'max_streak_number' => User::GOLD_DAILY_TASKS,
                'init_streak_number' => $user->init_daily_tasks,
            ],
            [
                'title' => 'achievement.tasks.diamond.title',
                'subtitle' => 'achievement.tasks.diamond.subtitle',
                'icon' => '/achievement/get-badge-icon/daily-task-diamond-badge.png',
                'obtained' => $user->daily_tasks >= User::DIAMOND_DAILY_TASKS,
                'max_streak_number' => User::DIAMOND_DAILY_TASKS,
                'init_streak_number' => $user->init_daily_tasks,
            ],
            [
                'title' => 'achievement.logins.bronze.title',
                'subtitle' => 'achievement.logins.bronze.subtitle',
                'icon' => '/achievement/get-badge-icon/login-bronze-badge.png',
                'obtained' => $user->daily_logins >= User::BRONZE_DAILY_LOGINS,
                'max_streak_number' => User::BRONZE_DAILY_LOGINS,
                'init_streak_number' => $user->init_daily_logins,
            ],
            [
                'title' => 'achievement.logins.silver.title',
                'subtitle' => 'achievement.logins.silver.subtitle',
                'icon' => '/achievement/get-badge-icon/login-silver-badge.png',
                'obtained' => $user->daily_logins >= User::SILVER_DAILY_LOGINS,
                'max_streak_number' => User::SILVER_DAILY_LOGINS,
                'init_streak_number' => $user->init_daily_logins,
            ],
            [
                'title' => 'achievement.logins.gold.title',
                'subtitle' => 'achievement.logins.gold.subtitle',
                'icon' => '/achievement/get-badge-icon/login-gold-badge.png',
                'obtained' => $user->daily_logins >= User::GOLD_DAILY_LOGINS,
                'max_streak_number' => User::GOLD_DAILY_LOGINS,
                'init_streak_number' => $user->init_daily_logins,
            ],
            [
                'title' => 'achievement.logins.diamond.title',
                'subtitle' => 'achievement.logins.diamond.subtitle',
                'icon' => '/achievement/get-badge-icon/login-diamond-badge.png',
                'obtained' => $user->daily_logins >= User::DIAMOND_DAILY_LOGINS,
                'max_streak_number' => User::DIAMOND_DAILY_LOGINS,
                'init_streak_number' => $user->init_daily_logins,
            ],
            [
                'title' => 'achievement.answers.bronze.title',
                'subtitle' => 'achievement.answers.bronze.subtitle',
                'icon' => '/achievement/get-badge-icon/answer-bronze-badge.png',
                'obtained' => $user->daily_answers >= User::BRONZE_DAILY_ANSWERS,
                'max_streak_number' => User::BRONZE_DAILY_ANSWERS,
                'init_streak_number' => $user->init_daily_answers,
            ],
            [
                'title' => 'achievement.answers.silver.title',
                'subtitle' => 'achievement.answers.silver.subtitle',
                'icon' => '/achievement/get-badge-icon/answer-silver-badge.png',
                'obtained' => $user->daily_answers >= User::SILVER_DAILY_ANSWERS,
                'max_streak_number' => User::SILVER_DAILY_ANSWERS,
                'init_streak_number' => $user->init_daily_answers,
            ],
            [
                'title' => 'achievement.answers.gold.title',
                'subtitle' => 'achievement.answers.gold.subtitle',
                'icon' => '/achievement/get-badge-icon/answer-gold-badge.png',
                'obtained' => $user->daily_answers >= User::GOLD_DAILY_ANSWERS,
                'max_streak_number' => User::GOLD_DAILY_ANSWERS,
                'init_streak_number' => $user->init_daily_answers,
            ],
            [
                'title' => 'achievement.answers.diamond.title',
                'subtitle' => 'achievement.answers.diamond.subtitle',
                'icon' => '/achievement/get-badge-icon/answer-diamond-badge.png',
                'obtained' => $user->daily_answers >= User::DIAMOND_DAILY_ANSWERS,
                'max_streak_number' => User::DIAMOND_DAILY_ANSWERS,
                'init_streak_number' => $user->init_daily_answers,
            ],
        );

        return ['success' => true, 'data' => $achievements];
    }

    /**
     * @param string $filename
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function getBadgeIcon($filename)
    {
        return response()->file(public_path('badges/' . $filename));
    }

    /**
     * @param Request $request
     *
     * @return array
     */
    public function getCallAccessToken(Request $request)
    {
        $token = app(CallTokenService::class)->create(Auth::user(), $request->room_id);

        return ['success' => true, 'token' => $token];
    }

    /**
     * Patient list for the admin portal's global patient page, read live from this service's database.
     *
     * Called by admin-service, which merges the results of the global and VN patient services.
     * - Without `ids`: returns the total and the `id`/`identity` of the first `limit` matching patients, ordered by identity.
     * - With `ids`: returns those patients with their treatment plan summary.
     *
     * @param Request $request
     * @return array
     */
    public function getPatientsForGlobalAdmin(Request $request)
    {
        $query = User::withTrashed()
            ->where(function ($query) {
                $query->where('email', '!=', env('KEYCLOAK_BACKEND_USERNAME'))->orWhereNull('email');
            })
            ->reorder('identity')
            ->orderBy('id');

        if ($request->filled('ids')) {
            $patients = $query->whereIn('id', (array) $request->input('ids'))->with('treatmentPlans')->get();

            return ['success' => true, 'data' => $patients->map(fn ($patient) => self::globalAdminPatientData($patient))->values()];
        }

        foreach (['country_id', 'clinic_id', 'phc_service_id', 'gender'] as $column) {
            if ($request->filled($column)) {
                $query->where($column, $request->input($column));
            }
        }

        // Each location scope is "clinic in [...] OR PHC service in [...]"; all scopes must match.
        foreach ((array) $request->input('location_scopes', []) as $scope) {
            $clinicIds = $scope['clinic_ids'] ?? [];
            $phcServiceIds = $scope['phc_service_ids'] ?? [];
            $query->where(function ($query) use ($clinicIds, $phcServiceIds) {
                $query->whereIn('clinic_id', $clinicIds)->orWhereIn('phc_service_id', $phcServiceIds);
            });
        }

        if ($request->filled('identity')) {
            $query->where('identity', 'like', '%' . $request->input('identity') . '%');
        }

        if ($request->filled('search_value')) {
            $searchValue = $request->input('search_value');
            $query->where(function ($query) use ($searchValue, $request) {
                $query->where('identity', 'like', '%' . $searchValue . '%');
                if (!$request->boolean('search_identity_only')) {
                    $query->orWhereHas('treatmentPlans', function (Builder $query) use ($searchValue) {
                        $query->where('name', 'like', '%' . $searchValue . '%');
                    });
                }
            });
        }

        if ($request->filled('age')) {
            $this->whereAge($query, $request->input('age'));
        }

        if ($request->filled('treatment_status')) {
            $today = Carbon::today();
            $status = (int) $request->input('treatment_status');
            if ($status === TreatmentPlan::FILTER_STATUS_ON_GOING) {
                $query->whereHas('treatmentPlans', function ($query) use ($today) {
                    $query->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today);
                });
            } elseif ($status === TreatmentPlan::FILTER_STATUS_PLANNED) {
                $query->whereDoesntHave('treatmentPlans', function ($query) use ($today) {
                    $query->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today);
                })->whereHas('treatmentPlans', function ($query) use ($today) {
                    $query->whereDate('start_date', '>', $today);
                });
            } elseif ($status === TreatmentPlan::FILTER_STATUS_FINISHED) {
                $query->whereDoesntHave('treatmentPlans', function ($query) use ($today) {
                    $query->whereDate('start_date', '>', $today)
                        ->orWhere(function ($query) use ($today) {
                            $query->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today);
                        });
                })->whereHas('treatmentPlans', function ($query) use ($today) {
                    $query->whereDate('end_date', '<', $today);
                });
            }
        }

        if ($request->has('health_condition_group_ids')) {
            $groupIds = (array) $request->input('health_condition_group_ids');
            $query->whereHas('treatmentPlans', fn ($query) => $query->whereIn('health_condition_group_id', $groupIds));
        }

        if ($request->has('health_condition_ids')) {
            $conditionIds = (array) $request->input('health_condition_ids');
            $query->whereHas('treatmentPlans', fn ($query) => $query->whereIn('health_condition_id', $conditionIds));
        }

        $total = (clone $query)->count();
        $patients = $query->limit((int) $request->input('limit', 60))->get(['id', 'identity']);

        return ['success' => true, 'total' => $total, 'data' => $patients];
    }

    /**
     * @param User $patient
     * @return array
     */
    private static function globalAdminPatientData(User $patient)
    {
        $today = Carbon::today()->toDateString();
        $treatmentPlans = $patient->treatmentPlans;

        return [
            'id' => $patient->id,
            'identity' => $patient->identity,
            'gender' => $patient->gender,
            'date_of_birth' => $patient->date_of_birth,
            'enabled' => $patient->enabled,
            'country_id' => $patient->country_id,
            'clinic_id' => $patient->clinic_id,
            'phc_service_id' => $patient->phc_service_id,
            'therapist_id' => $patient->therapist_id,
            'upcomingTreatmentPlan' => $treatmentPlans
                ->filter(fn ($plan) => $plan->start_date->toDateString() > $today)
                ->sortBy('start_date')
                ->first(),
            'ongoingTreatmentPlan' => $treatmentPlans
                ->filter(fn ($plan) => $plan->start_date->toDateString() <= $today && $plan->end_date->toDateString() >= $today)
                ->sortBy('start_date')
                ->values(),
            'lastTreatmentPlan' => $treatmentPlans->sortByDesc('end_date')->first(),
            'health_condition_group_ids' => $treatmentPlans->pluck('health_condition_group_id')->filter()->unique()->values(),
            'health_condition_ids' => $treatmentPlans->pluck('health_condition_id')->filter()->unique()->values(),
        ];
    }

    /**
     * @param integer $id
     * @return PatientResource
     */
    public function getById(int $id)
    {
        return new PatientResource(
            User::with('lastReferral')->findOrFail($id)
        );
    }

    /**
     * @param Request $request
     * @return array
     */
    public function getByIds(Request $request)
    {
        $patient_ids = $request->input('patient_ids', []);

        return [
            'success' => true,
            'data' => PatientListResource::collection(User::whereIn('id', $patient_ids)->get()),
        ];
    }

    /**
     * @return array
     */
    public function getPatientDataForPhoneService()
    {
        return [
            'data' => User::all(),
            'domain' => env('APP_DOMAIN')
        ];
    }

    public function getPatientRawData(Request $request)
    {
        $data = $request->all();
        $query = User::withTrashed()->whereNotNull('identity');

        if (isset($data['country'])) {
            $query->where('country_id', $data['country']);
        }

        if (isset($data['clinic'])) {
            $query->where('clinic_id', $data['clinic']);
        }

        if (isset($data['phc_service'])) {
            $query->where('phc_service_id', $data['phc_service']);
        }

        if (isset($data['search_value'])) {
            $query->where(function ($query) use ($data) {
                $query->where('identity', 'like', '%' . $data['search_value'] . '%');
            });
        }

        if (isset($data['filters'])) {
            $filters = $request->input('filters');
            $query->where(function ($query) use ($filters) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'date_of_birth') {
                        $dateOfBirth = date_create_from_format('d/m/Y', $filterObj->value);
                        $query->where('date_of_birth', date_format($dateOfBirth, config('settings.defaultTimestampFormat')));
                    } elseif (($filterObj->columnName === 'region' || $filterObj->columnName === 'clinic') && $filterObj->value !== '') {
                        $query->where('clinic_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'country' && $filterObj->value !== '') {
                        $query->where('country_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'phc_service' && $filterObj->value !== '') {
                        $query->where('phc_service_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'treatment_status') {
                        if ($filterObj->value == User::FINISHED_TREATMENT_PLAN) {
                            $query->whereHas('treatmentPlans', function (Builder $query) {
                                $query->whereDate('end_date', '<', Carbon::now());
                            })->whereDoesntHave('treatmentPlans', function (Builder $query) {
                                $query->whereDate('end_date', '>', Carbon::now());
                            })->whereDoesntHave('treatmentPlans', function (Builder $query) {
                                $query->whereDate('start_date', '<=', Carbon::now())
                                    ->whereDate('end_date', '>=', Carbon::now());
                            });
                        } elseif ($filterObj->value == User::PLANNED_TREATMENT_PLAN) {
                            $query->whereHas('treatmentPlans', function (Builder $query) {
                                $query->whereDate('end_date', '>', Carbon::now());
                            })->whereDoesntHave('treatmentPlans', function (Builder $query) {
                                $query->whereDate('start_date', '<=', Carbon::now())
                                    ->whereDate('end_date', '>=', Carbon::now());
                            });
                        } else {
                            $query->whereHas('treatmentPlans', function (Builder $query) {
                                $query->whereDate('start_date', '<=', Carbon::now())
                                    ->whereDate('end_date', '>=', Carbon::now());
                            });
                        }
                    } elseif ($filterObj->columnName === 'gender') {
                        $query->where($filterObj->columnName, $filterObj->value);
                    } elseif ($filterObj->columnName === 'age') {
                        $this->whereAge($query, $filterObj->value);
                    } elseif ($filterObj->columnName === 'ongoing_treatment_plan') {
                        $query->whereHas('treatmentPlans', function (Builder $query) use ($filterObj) {
                            $query->where('name', 'like', '%' .  $filterObj->value . '%');
                        });
                    } else {
                        $query->where($filterObj->columnName, 'like', '%' .  $filterObj->value . '%');
                    }
                }
            });
        }

        $patients = $query->with([
            'treatmentPlans',
            'assistiveTechnologies',
        ])->withCount('callHistories')->get();

        return [
            'success' => true,
            'data' => PatientRawDataResource::collection($patients),
        ];
    }

    /**
     * Get PHC worker patients for mobile app.
     *
     * @return array
     * @throws \Exception
     */
    public function getPhcWorkerPatients()
    {
        $user = Auth::user();

        $query = User::with('lastReferral')->where(function ($query) use ($user) {
            $query->where('phc_worker_id', $user->therapist_user_id)->orWhereJsonContains('supplementary_phc_workers', intval($user->therapist_user_id));
        });

        $patients = $query->get();

        // Get therapists data from therapist service.
        $therapistResponse = Http::withToken(
            Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE)
        )
            ->get(env('THERAPIST_SERVICE_URL') . '/therapists-by-country', ['country_id' => $user->country_id])
            ->json('data', []);

        $therapists = collect($therapistResponse)->keyBy('id');
        $patients->transform(function ($patient) use ($therapists) {
            $leadTherapistData = [];

            $leadTherapistId = $patient->therapist_id;
            $leadTherapist = $therapists[$leadTherapistId] ?? null;

            if ($leadTherapist) {
                $leadTherapistData[] =  [
                    'first_name' => $leadTherapist['first_name'],
                    'last_name'  => $leadTherapist['last_name'],
                    'type'      => 'lead',
                ];
            }

            $supplementaryTherapistIds = (array) ($patient->secondary_therapists ?? []);

            $supplementaryTherapists = collect($supplementaryTherapistIds)
                ->map(fn($id) => $therapists[$id] ?? null)
                ->filter()
                ->map(fn($therapist) => [
                    'first_name' => $therapist['first_name'],
                    'last_name'  => $therapist['last_name'],
                    'type'      => 'supplementary',
                ])
                ->toArray();

            $patient->referral_therapists = array_merge($leadTherapistData, $supplementaryTherapists);
            return $patient;
        });

        // Get screening questionnaires data from admin service.
        $screeningQuestionnaireResponse = Http::withToken(
            Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE)
        )
            ->get(env('ADMIN_SERVICE_URL') . '/screening-questionnaires/all')
            ->json('data', []);

        $screeningQuestionnairesByUser = collect($screeningQuestionnaireResponse)
            ->flatMap(function ($questionnaire) {
                return collect($questionnaire['answers'] ?? [])
                    ->map(fn($answer) => [
                        'user_id' => $answer['user_id'],
                        'questionnaire' => $questionnaire,
                    ]);
            })
            ->groupBy('user_id')
            ->map(
                fn($items) =>
                $items->pluck('questionnaire')->unique('id')->values()
            );


        $therapistUnreadAppointmentCountByPatient = Appointment::where('therapist_id', $user->therapist_user_id)
            ->whereIn('patient_status', [
                Appointment::STATUS_CANCELLED,
                Appointment::STATUS_REJECTED,
                Appointment::STATUS_ACCEPTED
            ])
            ->where('unread', true)
            ->selectRaw('patient_id, COUNT(*) as total')
            ->groupBy('patient_id')
            ->get()
            ->keyBy('patient_id');

        $patients->transform(function ($patient) use ($screeningQuestionnairesByUser, $therapistUnreadAppointmentCountByPatient) {
            $patient->interviewed_questionnaires = $screeningQuestionnairesByUser
                ->get($patient->id, collect())
                ->pluck('id')
                ->values();

            $patient->unread_appointments_count = $therapistUnreadAppointmentCountByPatient[$patient->id]?->total ?? 0;

            return $patient;
        });

        return ['success' => true, 'data' => PatientListMobileResource::collection($patients)];
    }
}
