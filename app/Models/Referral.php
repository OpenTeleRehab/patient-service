<?php

namespace App\Models;

use App\Mail\PatientReferralMail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use App\Helpers\UserHelper;
use Spatie\Activitylog\Models\Activity as ActivityLog;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Referral extends Model
{
    use SoftDeletes, LogsActivity;

    const STATUS_INVITED = 'invited';
    const STATUS_DECLINED = 'declined';
    const STATUS_ACCEPTED = 'accepted';
    const LEAD_PHC_WORKER = 'lead';
    const SUPPLEMENTARY_PHC_WORKER = 'supplementary';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'patient_id',
        'phc_worker_id',
        'to_region_id',
        'to_clinic_id',
        'status',
        'request_reason',
        'reject_reason'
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
     * Get the patient associated with this referral.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function patient()
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    /**
     * Get all referral assignments for this referral.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function referralAssignments()
    {
        return $this->hasMany(ReferralAssignment::class);
    }

    /**
     * Get the latest referral assignment for this referral.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function latestReferralAssignment()
    {
        return $this->hasOne(ReferralAssignment::class)->latestOfMany();
    }

    /**
     * Bootstrap the model and its traits.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();

        self::creating(function ($referral) {
            $authUser = Auth::user();
            $referral->status = self::STATUS_INVITED;

            if ($authUser->user_type === User::GROUP_PHC_WORKER && $authUser->therapist_user_id !== null) {
                $referral->phc_worker_id = $authUser->therapist_user_id;
            }
        });

        self::creating(function ($referral) {
            // Send notification to rehab service admin.
            Http::withToken(Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE))->post(env('ADMIN_SERVICE_URL') . '/notifications/patient-referral', [
                'clinic_id' => $referral->to_clinic_id,
                'region_id' => $referral->to_region_id,
                'phc_worker_id' => $referral->phc_worker_id,
            ])->throw();
        });

        self::updated(function ($referral) {
            if ($referral->status === self::STATUS_DECLINED) {
                $therapistAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
                $adminAccessToken = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);

                $healthcareWorker = Http::withToken($therapistAccessToken)->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
                    'id' => $referral->phc_worker_id,
                ])->throw();

                $rehabServiceAdmin = Http::withToken($adminAccessToken)
                    ->get(env('ADMIN_SERVICE_URL') . '/internal/user/' . Auth::user()->admin_user_id)
                    ->throw();

                if ($healthcareWorker->successful() && $rehabServiceAdmin->successful()) {
                    $healthcareWorker = $healthcareWorker->json();
                    $rehabServiceAdmin = $rehabServiceAdmin->json();

                    Mail::to($healthcareWorker['email'])->send(
                        new PatientReferralMail(
                            'rehab-service-admin-declines-the-patient-referral-request',
                            UserHelper::getFullName($healthcareWorker['last_name'], $healthcareWorker['first_name'], $healthcareWorker['language_id']),
                            UserHelper::getFullName($rehabServiceAdmin['data']['last_name'], $rehabServiceAdmin['data']['first_name'], $healthcareWorker['language_id']),
                            $healthcareWorker['language_id'],
                        )
                    );
                }
            }
        });
    }
}
