<?php

namespace App\Helpers;

use App\Models\Forwarder;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells the patient's lead and secondary therapists that the patient completed activities, so the therapist web app
 * refreshes its patient list (the completion progress). Data only: the web app's service worker shows a notification
 * only when none of its tabs is visible.
 */
class ActivityCompletionPush
{
    const EVENT = 'activity_completion';
    const TITLE_KEY = 'activity_completion.notification.title';
    const BODY_KEY = 'activity_completion.notification.body';

    /**
     * After the response, so the patient app doesn't wait for it.
     *
     * @param \App\Models\User $patient
     *
     * @return void
     */
    public static function dispatch(User $patient): void
    {
        $patientId = $patient->id;

        dispatch(function () use ($patientId) {
            try {
                self::send(User::find($patientId));
            } catch (\Exception $e) {
                Log::error('Activity completion push failed', ['patient_id' => $patientId, 'error' => $e->getMessage()]);
            }
        })->afterResponse();
    }

    /**
     * @param \App\Models\User|null $patient
     *
     * @return void
     */
    private static function send(?User $patient): void
    {
        $therapistIds = collect([$patient?->therapist_id])
            ->merge($patient?->secondary_therapists ?? [])
            ->filter()
            ->unique();

        if ($therapistIds->isEmpty()) {
            return;
        }

        $accessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
        $translations = [];

        foreach ($therapistIds as $therapistId) {
            // Unlike `therapist/by-id`, with the devices
            $response = Http::withToken($accessToken)
                ->get(env('THERAPIST_SERVICE_URL') . '/phc-workers/by-id', ['id' => $therapistId]);
            $therapist = $response->successful() ? $response->json('data') : null;
            $tokens = collect($therapist['devices'] ?? [])->pluck('fcm_token')->filter();

            if ($tokens->isEmpty()) {
                continue;
            }

            $languageId = $therapist['language_id'] ?? null;
            $translations[$languageId] ??= TranslationHelper::getRecipientTranslations($languageId, 'therapist_portal');
            $patientName = UserHelper::getFullName($patient->last_name, $patient->first_name, $languageId);
            $title = ($translations[$languageId][self::TITLE_KEY] ?? '') ?: 'Activities completed';
            $body = str_replace('${patient_name}', $patientName, ($translations[$languageId][self::BODY_KEY] ?? '') ?: '${patient_name} completed activities');

            foreach ($tokens as $token) {
                FirebaseService::send([
                    'token' => $token,
                    'data' => [
                        'event_type' => self::EVENT,
                        'patient_id' => (string) $patient->id,
                        'title' => $title,
                        'body' => $body,
                    ],
                ]);
            }
        }
    }
}
