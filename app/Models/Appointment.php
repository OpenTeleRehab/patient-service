<?php

namespace App\Models;

use App\Events\AppointmentEvent;
use App\Exceptions\AppointmentOverlapCheckException;
use App\Helpers\TranslationHelper;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Spatie\Activitylog\Models\Activity as ActivityLog;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Appointment extends Model
{
    use HasFactory, LogsActivity;

    const STATUS_INVITED = 'invited';
    const STATUS_ACCEPTED = 'accepted';
    const STATUS_REJECTED = 'rejected';
    const STATUS_CANCELLED = 'cancelled';

    // Long enough for the check, the call to the therapist service (5s timeout) and the save with its notification.
    const OVERLAP_LOCK_SECONDS = 30;
    const OVERLAP_LOCK_WAIT_SECONDS = 10;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'therapist_id',
        'patient_id',
        'therapist_status',
        'patient_status',
        'start_date',
        'end_date',
        'note',
        'created_by_therapist',
        'unread',
        'type',
    ];

    /**
     * The attributes that should be cast to native types.
     * This format will be used when the model is serialized to an array or JSON
     *
     * @var array
     */
    protected $casts = [
        'start_date' => 'datetime:Y-m-d H:i:s',
        'end_date' => 'datetime:Y-m-d H:i:s',
        'created_by_therapist' => 'boolean',
    ];

    /**
     * Exclude appointments that either participant has cancelled or rejected.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive(Builder $query): Builder
    {
        $inactiveStatuses = [self::STATUS_CANCELLED, self::STATUS_REJECTED];

        return $query->whereNotIn('therapist_status', $inactiveStatuses)
            ->whereNotIn('patient_status', $inactiveStatuses);
    }

    /**
     * Whether either participant has cancelled the appointment.
     *
     * @return bool
     */
    public function isCancelled(): bool
    {
        return $this->therapist_status === self::STATUS_CANCELLED || $this->patient_status === self::STATUS_CANCELLED;
    }

    /**
     * Parse an appointment's start and end, both `Y-m-d H:i:s` in UTC.
     *
     * @param mixed $from
     * @param mixed $to
     *
     * @return \Carbon\Carbon[]|null [start, end], or null unless both are valid and the end is after the start.
     */
    public static function parseTimeRange($from, $to): ?array
    {
        $validator = Validator::make(['from' => $from, 'to' => $to], [
            'from' => 'required|string|date_format:Y-m-d H:i:s',
            'to' => 'required|string|date_format:Y-m-d H:i:s|after:from',
        ]);

        if ($validator->fails()) {
            return null;
        }

        return [Carbon::createFromFormat('Y-m-d H:i:s', $from), Carbon::createFromFormat('Y-m-d H:i:s', $to)];
    }

    /**
     * Run the overlap check and the save that follows it while no other request of this service books the therapist
     * or the patient, so two requests at once cannot both pass the check.
     * The therapist service books health workers on its own, so a request there can still race one here.
     *
     * @param integer $therapistId
     * @param integer $patientId
     * @param callable $callback
     *
     * @return mixed What the callback returns.
     *
     * @throws \App\Exceptions\AppointmentOverlapCheckException When another booking holds the lock for too long.
     */
    public static function withOverlapLock($therapistId, $patientId, callable $callback)
    {
        // Always taken in the same order, so two requests cannot each hold the lock the other waits for.
        $keys = ['appointment-overlap:patient:' . $patientId, 'appointment-overlap:therapist:' . $therapistId];
        sort($keys);

        $locks = [];
        try {
            foreach ($keys as $key) {
                $lock = Cache::lock($key, self::OVERLAP_LOCK_SECONDS);
                $lock->block(self::OVERLAP_LOCK_WAIT_SECONDS);
                $locks[] = $lock;
            }

            return $callback();
        } catch (LockTimeoutException $e) {
            throw new AppointmentOverlapCheckException('Timed out waiting for the appointment overlap lock', 0, $e);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Count active appointments that overlap the given time range, for the therapist or the patient here,
     * plus the therapist's appointments with other therapists or healthcare workers in the therapist service.
     *
     * @param \DateTimeInterface|string $startDate
     * @param \DateTimeInterface|string $endDate
     * @param integer $therapistId
     * @param integer $patientId
     * @param integer|null $ignoreAppointmentId
     *
     * @return integer
     *
     * @throws \App\Exceptions\AppointmentOverlapCheckException When the therapist service cannot tell.
     */
    public static function countOverlap($startDate, $endDate, $therapistId, $patientId, $ignoreAppointmentId = null): int
    {
        $overlap = self::active()->where(function ($query) use ($therapistId, $patientId) {
            $query->where('therapist_id', $therapistId)
                ->orWhere('patient_id', $patientId);
        })->where('start_date', '<', $endDate)->where('end_date', '>', $startDate);

        if ($ignoreAppointmentId) {
            $overlap->where('id', '!=', $ignoreAppointmentId);
        }

        $count = $overlap->count();

        // Already refused here: no need to ask the therapist service.
        if ($count) {
            return $count;
        }

        return self::countTherapistServiceOverlap($startDate, $endDate, $therapistId);
    }

    /**
     * Count the therapist's appointments with other therapists or healthcare workers in the therapist service.
     * Fails closed: an answer that cannot be read is an error, never "no overlap".
     *
     * @param \DateTimeInterface|string $startDate
     * @param \DateTimeInterface|string $endDate
     * @param integer $therapistId
     *
     * @return integer
     *
     * @throws \App\Exceptions\AppointmentOverlapCheckException
     */
    public static function countTherapistServiceOverlap($startDate, $endDate, $therapistId): int
    {
        try {
            $response = Http::timeout(5)->withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE),
            ])->get(env('THERAPIST_SERVICE_URL') . '/appointments/count/overlap', [
                'start_date' => Carbon::parse($startDate)->format('Y-m-d H:i:s'),
                'end_date' => Carbon::parse($endDate)->format('Y-m-d H:i:s'),
                'therapist_id' => $therapistId,
            ]);
        } catch (\Throwable $e) {
            throw new AppointmentOverlapCheckException('Therapist service overlap check failed: ' . $e->getMessage(), 0, $e);
        }

        $count = data_get($response->json(), 'data');

        if (!$response->successful() || !is_numeric($count)) {
            throw new AppointmentOverlapCheckException('Therapist service overlap check failed with status ' . $response->status());
        }

        return (int) $count;
    }

    /**
     * Limit to appointments within 24 hours from a UTC start (the start of the viewer's local day).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $utcStart Y-m-d H:i:s in UTC
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOnDay(Builder $query, $utcStart): Builder
    {
        $start = Carbon::parse($utcStart, 'UTC');

        return $query->where('start_date', '>=', $start)
            ->where('start_date', '<', $start->copy()->addDay());
    }

    /**
     * Value of the patient list's next_appointment filter (UTC start of the selected day), or null.
     * Only that filter is decoded; the others are skipped.
     *
     * @param \Illuminate\Http\Request $request
     * @return string|null
     */
    public static function nextAppointmentFilter($request): ?string
    {
        foreach ((array) $request->input('filters', []) as $filter) {
            if (!is_string($filter) || !str_contains($filter, '"next_appointment"')) {
                continue;
            }

            $filterObj = json_decode($filter);
            if (($filterObj->columnName ?? null) === 'next_appointment') {
                return ($filterObj->value ?? '') !== '' ? $filterObj->value : null;
            }
        }

        return null;
    }

    /**
     * Get the options for activity logging.
     *
     * @return \Spatie\Activitylog\Support\LogOptions
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->logExcept(['id', 'created_at', 'updated_at', 'created_by_therapist']);
    }

    /**
     * Modify the activity properties before it is saved.
     *
     * @param \Spatie\Activitylog\Models\Activity $activity
     * @param string $eventName
     * @return void
     */
    public function beforeActivityLogged(ActivityLog $activity, string $eventName)
    {
        $authUser = Auth::user();
        if ($authUser->therapist_user_id || $authUser->admin_user_id) {
            $activity->causer_id = $authUser->therapist_user_id ?? $authUser->admin_user_id;
            $activity->log_name = $authUser->therapist_user_id ? ExtendActivity::THERAPIST_SERVICE : ExtendActivity::ADMIN_SERVICE;
            $activity->country_id = $authUser->country_id;
            $activity->clinic_id = $authUser->clinic_id ?: null;
            $activity->phc_service_id = $authUser->phc_service_id ?: null;
            $activity->province_id = $authUser->province_id;
            $activity->region_id = $authUser->region_id;
        }
    }

    /**
     * Bootstrap the model and its traits.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope('where', function (Builder $builder) {
            // Prevent if the deleted patient.
            // TODO: Remove appointment if patient deleted.
            $builder->has('patient');
        });

        self::created(function ($appointment) {
            try {
                self::notification($appointment, 'invitation');
            } catch (\Exception $e) {
                Log::error($e->getMessage());
            }
        });

        self::updated(function ($appointment) {
            if ($appointment->assistiveTechnology) {
                $assistiveTechnology = AssistiveTechnology::where('appointment_id', $appointment->id)->first();
                $assistiveTechnology->update(['follow_up_date' => date_format($appointment->start_date, config('settings.defaultTimestampFormat'))]);
            }
        });

        self::deleted(function ($appointment) {
            if ($appointment->assistiveTechnology) {
                $assistiveTechnology = AssistiveTechnology::where('appointment_id', $appointment->id)->first();
                $assistiveTechnology->update(['follow_up_date' => null, 'appointment_id' => null]);
            }
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function patient()
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    /**
     * Get healthcare worker devices
     *
     * @param $id
     * @return array|mixed
     * @throws \Illuminate\Http\Client\ConnectionException
     */
    public function phcWorker($id)
    {
        $accessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);

        $userResponse = Http::withToken($accessToken)->get(env('THERAPIST_SERVICE_URL') . '/phc-workers/by-id', [
            'id' => $id
        ]);

        if ($userResponse->successful()) {
            $userResponse = $userResponse->json();
            return $userResponse['data'];
        }

        return null;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function assistiveTechnology()
    {
        return $this->belongsTo(AssistiveTechnology::class, 'id', 'appointment_id');
    }

    /**
     * @param \App\Models\User $user
     * @param \App\Models\Appointment $appointment
     * @param string $title
     *
     * @return bool
     */
    public static function notification($appointment, $status)
    {
        if (in_array($status, ['accepted', 'rejected'])) {
            if ($appointment->created_by_therapist) {
                $user = $appointment->phcWorker($appointment->therapist_id);
                $patient = $appointment->patient;
                $participantName = sprintf('%s %s', $patient->last_name, $patient->first_name);
            } else {
                $user = $appointment->patient;
                $phcWorker = $appointment->phcWorker($appointment->therapist_id);
                $participantName = sprintf('%s %s', $phcWorker['last_name'], $phcWorker['first_name']);
            }

            $translations = TranslationHelper::getTranslations($user['language_id']);

            $title = $translations['appointment.updated_appointment_with'] ?? '';
            $title .= sprintf(' %s', $participantName);
            $title .= sprintf(' %s', $translations['appointment.invitation.' . $status] ?? '');
        } else {
            if ($appointment->created_by_therapist || $appointment->therapist_status === self::STATUS_ACCEPTED) {
                $user = $appointment->patient;
                $phcWorker = $appointment->phcWorker($appointment->therapist_id);
                $participantName = sprintf('%s %s', $phcWorker['last_name'], $phcWorker['first_name']);
            } else {
                $user = $appointment->phcWorker($appointment->therapist_id);
                $patient = $appointment->patient;
                $participantName = sprintf('%s %s', $patient->last_name, $patient->first_name);
            }

            $translations = TranslationHelper::getTranslations($user['language_id']);

            $title = $translations['appointment.' . $status . '_appointment_with'] ?? '';
            $title .= sprintf(' %s', $participantName);
        }

        // A patient here or a health worker from the therapist service: both have a token per device.
        $devices = $user instanceof User ? $user->devices : ($user['devices'] ?? []);

        foreach ($devices as $device) {
            $fcmToken = $device['fcm_token'];
            $fcmToken && event(new AppointmentEvent($fcmToken, $title, $appointment->start_date, $appointment->end_date));
        }

        return true;
    }
}
