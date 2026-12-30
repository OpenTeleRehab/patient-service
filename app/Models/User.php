<?php

namespace App\Models;

use App\Helpers\RocketChatHelper;
use App\Jobs\SendAccountDisabledPush;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Activity as ActivityLog;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

class User extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes, LogsActivity;

    const ADMIN_GROUP_GLOBAL_ADMIN = 'global_admin';
    const ADMIN_GROUP_COUNTRY_ADMIN = 'country_admin';
    const ADMIN_GROUP_REGIONAL_ADMIN = 'regional_admin';
    const ADMIN_GROUP_CLINIC_ADMIN = 'clinic_admin';
    const ADMIN_GROUP_PHC_SERVICE_ADMIN = 'phc_service_admin';
    const GROUP_THERAPIST = 'therapist';
    const GROUP_PATIENT = 'patient';
    const GROUP_PHC_WORKER = 'phc_worker';
    const GROUP_ORGANIZATION_ADMIN = 'organization_admin';
    const GROUP_REGIONAL_ADMIN = 'regional_admin';
    const GROUP_PHC_SERVICE_ADMIN = 'phc_service_admin';
    const FINISHED_TREATMENT_PLAN = 1;
    const PLANNED_TREATMENT_PLAN = 2;
    const SECONDARY_TERAPIST = 2;
    const SUPPLEMENTARY_PHC_WORKER = 2;

    const BRONZE_DAILY_LOGINS = 4;
    const SILVER_DAILY_LOGINS = 8;
    const GOLD_DAILY_LOGINS = 12;
    const DIAMOND_DAILY_LOGINS = 16;

    const BRONZE_DAILY_TASKS = 5;
    const SILVER_DAILY_TASKS = 15;
    const GOLD_DAILY_TASKS = 25;
    const DIAMOND_DAILY_TASKS = 35;

    const BRONZE_DAILY_ANSWERS = 2;
    const SILVER_DAILY_ANSWERS = 5;
    const GOLD_DAILY_ANSWERS = 8;
    const DIAMOND_DAILY_ANSWERS = 11;

    const REHAB_SERVICE = 'rehab';
    const PHC_SERVICE = 'phc';
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'email',
        'first_name',
        'last_name',
        'gender',
        'date_of_birth',
        'note',
        'country_id',
        'clinic_id',
        'phone',
        'identity',
        'therapist_id',
        'enabled',
        'password',
        'otp_code',
        'language_id',
        'term_and_condition_id',
        'chat_user_id',
        'chat_password',
        'chat_rooms',
        'last_login',
        'secondary_therapists',
        'created_by',
        'dial_code',
        'privacy_and_policy_id',
        'completed_percent',
        'total_pain_threshold',
        'kid_theme',
        'init_daily_tasks',
        'init_daily_logins',
        'init_daily_answers',
        'daily_tasks',
        'daily_logins',
        'daily_answers',
        'last_reminder',
        'location',
        'region_id',
        'province_id',
        'phc_service_id',
        'phc_worker_id',
        'supplementary_phc_workers',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password', 'remember_token', 'otp_code',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'chat_rooms' => 'array',
        'secondary_therapists' => 'array',
        'supplementary_phc_workers' => 'array',
        'last_reminder' => 'datetime',
    ];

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
            ->logExcept(['id', 'created_at', 'updated_at']);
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
        $request = request();
        $authUser = Auth::user();

        if ($authUser?->therapist_user_id || $authUser?->admin_user_id) {
            $activity->causer_id = $authUser->therapist_user_id ?? $authUser->admin_user_id;
            $activity->log_name = $authUser->therapist_user_id ? ExtendActivity::THERAPIST_SERVICE : ExtendActivity::ADMIN_SERVICE;
            $activity->country_id = $authUser->country_id;
            $activity->clinic_id = $authUser->clinic_id ?: null;
            $activity->phc_service_id = $authUser->phc_service_id ?: null;
            $activity->province_id = $authUser->province_id;
            $activity->region_id = $authUser->region_id;
        } elseif($request->has('user_id') && $request->has('user_type')) {
            $activity->causer_id = $request['user_id'];
            $activity->log_name = $request['user_type'] === self::GROUP_THERAPIST ? ExtendActivity::THERAPIST_SERVICE : ExtendActivity::ADMIN_SERVICE;
            $activity->country_id = $request->input('country_id') ?: null;
            $activity->clinic_id = $request->input('clinic_id') ?: null;
            $activity->phc_service_id = $request->input('phc_service_id') ?: null;
            $activity->province_id = $request->input('province_id') ?: null;
            $activity->region_id = $request->input('region_id') ?: null;
        }

        if ($eventName === 'updated') {
            $activity->attribute_changes = [
                'old' => ['identity' => $this->identity],
                'attributes' => ['identity' => $this->identity],
            ];
        } elseif ($eventName === 'deleted') {
            $activity->attribute_changes = [
                'old' => ['identity' => $this->identity],
            ];
        } else {
            $activity->attribute_changes = [
                'attributes' => ['identity' => $this->identity],
            ];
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

        // Set default order by status (active/inactive), last name, and first name.
        static::addGlobalScope('order', function (Builder $builder) {
            // Add treatment status order here.
            $builder->orderBy('last_name');
            $builder->orderBy('first_name');
        });

        self::updated(function ($user) {
            try {
                RocketChatHelper::updateUser($user->chat_user_id, [
                    'active' => boolval($user->enabled),
                    'name' => $user->last_name . ' ' . $user->first_name
                ]);
            } catch (\Exception $e) {
                Log::error($e->getMessage());
            }

            // The patient signs in with their phone number: a new one ends their sessions like a deactivation does.
            // An emptied number is a delete, which pushes once it's done.
            $phoneChanged = $user->wasChanged('phone') && $user->phone !== '';

            if ($phoneChanged) {
                $user->tokens()->delete();
            }

            if (($user->wasChanged('enabled') && !$user->enabled) || $phoneChanged) {
                $user->sendAccountDisabledPush();
            }
        });

        // After the delete, not before: the app checks this push by logging in again, which must already be refused
        self::deleted(function ($user) {
            $user->sendAccountDisabledPush();

            // Its devices are free for whoever signs in on them next; a permanent delete already cascaded them.
            $user->devices()->delete();
        });

        self::deleting(function ($user) {
            // Loaded now: a permanent delete cascades to the devices before `deleted` can push to them.
            $user->loadMissing('devices');

            try {
                RocketChatHelper::deleteUser($user->chat_user_id);
            } catch (\Exception $e) {
                Log::error($e->getMessage());
            }
        });
    }

    /**
     * The devices the patient is signed in on, each with its own push tokens.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function devices()
    {
        return $this->hasMany(Device::class);
    }

    /**
     * Tell each of the patient's devices that the account can no longer be used.
     *
     * @return void
     */
    public function sendAccountDisabledPush(): void
    {
        $this->devices->pluck('fcm_token')->filter()->unique()->each(
            fn ($fcmToken) => SendAccountDisabledPush::dispatch($fcmToken)->afterCommit()
        );
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function treatmentPlans()
    {
        return $this->hasMany(TreatmentPlan::class, 'patient_id', 'id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function appointments()
    {
        return $this->hasMany(Appointment::class, 'patient_id', 'id');
    }

    /**
     * Next active upcoming appointment, limited to the given day (UTC start) when set.
     *
     * @param string|null $day
     * @return \App\Models\Appointment|null
     */
    public function nextAppointment(?string $day = null)
    {
        return $this->appointments()
            ->active()
            ->where('start_date', '>', Carbon::now())
            ->when($day, fn ($query) => $query->onDay($day))
            ->orderBy('start_date')
            ->first();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function assistiveTechnologies()
    {
        return $this->hasMany(AssistiveTechnology::class, 'patient_id', 'id');
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function callHistories()
    {
        return $this->hasMany(CallHistory::class, 'patient_id', 'id');
    }

    /**
     * Get the user's full name.
     *
     * @return string
     */
    public function getFullNameAttribute()
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function referrals()
    {
        return $this->hasMany(Referral::class, 'patient_id');
    }

    public function lastReferral()
    {
        return $this->hasOne(Referral::class, 'patient_id')->latestOfMany();
    }
}
