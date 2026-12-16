<?php

namespace App\Models;

use App\Mail\PatientReferralMail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Auth;
use App\Helpers\UserHelper;
use App\Helpers\FirebaseService;
use App\Helpers\TranslationHelper;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Models\Activity as ActivityLog;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class ReferralAssignment extends Model
{
    use LogsActivity;

    const STATUS_INVITED = 'invited';
    const STATUS_DECLINED = 'declined';
    const STATUS_ACCEPTED = 'accepted';

    // The push to the therapist a referral is assigned to (`sendAssignedPush`)
    const PUSH_EVENT = 'referral_assignment';
    const PUSH_TITLE_KEY = 'referral_assignment.notification.title';
    const PUSH_BODY_KEY = 'referral_assignment.notification.body';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'referral_id',
        'therapist_id',
        'accepted_by',
        'status',
        'reason',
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
     * Bootstrap the model and its traits.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();

        self::created(function ($assignment) {
            $therapistAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
            $adminAccessToken = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);

            $therapist = Http::withToken($therapistAccessToken)->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
                'id' => $assignment->therapist_id,
            ])->throw();

            $rehabServiceAdmin = Http::withToken($adminAccessToken)
                ->get(env('ADMIN_SERVICE_URL') . '/internal/user/' . $assignment->accepted_by)
                ->throw();

            if ($therapist->successful()) {
                $therapist = $therapist->json();

                if ($therapist['notify_email']) {
                    Mail::to($therapist['email'])->send(
                        new PatientReferralMail(
                            'new-assigned-patient-referral-request-from-a-rehab-service-admin',
                            UserHelper::getFullName($therapist['last_name'], $therapist['first_name'], $therapist['language_id']),
                            UserHelper::getFullName($rehabServiceAdmin['data']['last_name'], $rehabServiceAdmin['data']['first_name'], $therapist['language_id']),
                             $therapist['language_id'] ?? null,
                            $therapist['language_id'] ?? null,
                        )
                    );
                }
            }

            // Not to undo the assignment when it fails
            try {
                self::sendAssignedPush($assignment, $rehabServiceAdmin['data']);
            } catch (\Exception $e) {
                Log::error('Referral assignment push failed', ['error' => $e->getMessage()]);
            }
        });

        self::updated(function ($assignment) {
            $therapistAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
            $adminAccessToken = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);

            $healthcareWorker = Http::withToken($therapistAccessToken)->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
                'id' => $assignment->referral->phc_worker_id,
            ])->throw();

            $therapist = Http::withToken($therapistAccessToken)->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
                'id' => $assignment->therapist_id,
            ])->throw();

            if ($healthcareWorker->successful() && $therapist->successful()) {
                $healthcareWorker = $healthcareWorker->json();

                if ($healthcareWorker['notify_email'] && $assignment->status === self::STATUS_ACCEPTED) {
                    $prefix = 'therapist-accepts-the-assigned-patient-referral-request-for-healthcare-worker';

                    Mail::to($healthcareWorker['email'])->send(
                        new PatientReferralMail(
                            $prefix,
                            UserHelper::getFullName($healthcareWorker['last_name'], $healthcareWorker['first_name'], $healthcareWorker['language_id']),
                            UserHelper::getFullName($therapist['last_name'], $therapist['first_name'], $healthcareWorker['language_id']),
                            $healthcareWorker['language_id'] ?? null,
                        )
                    );
                }
            }

            // Send notification to rehab service admin.
            Http::withToken($adminAccessToken)->post(env('ADMIN_SERVICE_URL') . '/notifications/patient-referral-assignment', [
                'clinic_id' => $assignment->referral->to_clinic_id,
                'therapist_id' => $assignment->therapist_id,
                'status' => $assignment->status,
            ])->throw();
        });
    }

    /**
     * Get the referral associated with this referral assignment.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function referral()
    {
        return $this->belongsTo(Referral::class);
    }

    /**
     * Push to the devices of the therapist the referral is assigned to (e.g. the therapist web app, which reloads its
     * referrals), besides the email. The text falls back to English until its translations are added.
     *
     * @param \App\Models\ReferralAssignment $assignment
     * @param array $admin The rehab service admin who assigned it
     *
     * @return void
     */
    private static function sendAssignedPush(self $assignment, array $admin): void
    {
        // Unlike `therapist/by-id`, with the devices
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/phc-workers/by-id', ['id' => $assignment->therapist_id]);
        $therapist = $response->successful() ? $response->json('data') : null;
        $tokens = collect($therapist['devices'] ?? [])->pluck('fcm_token')->filter();

        if ($tokens->isEmpty()) {
            return;
        }

        $languageId = $therapist['language_id'] ?? null;
        $translations = TranslationHelper::getRecipientTranslations($languageId, 'therapist_portal');
        $sender = UserHelper::getFullName($admin['last_name'], $admin['first_name'], $languageId);
        $title = ($translations[self::PUSH_TITLE_KEY] ?? '') ?: 'New patient referral';
        $body = str_replace('${sender_name}', $sender, ($translations[self::PUSH_BODY_KEY] ?? '') ?: '${sender_name} assigned a patient referral to you');

        foreach ($tokens as $token) {
            FirebaseService::send([
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => ['event_type' => self::PUSH_EVENT],
            ]);
        }
    }
}
