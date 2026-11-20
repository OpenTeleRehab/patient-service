<?php

namespace App\Http\Controllers;

use App\Events\PodcastNotificationEvent;
use App\Helpers\TranslationHelper;
use App\Models\Forwarder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

class NotificationController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void|null
     */
    public function pushNotification(Request $request)
    {
        $identity = $request->input('identity');
        $id = $request->input('_id');
        $rid = $request->input('rid');
        $title = $request->input('title');
        $senderChatUserId = $this->senderChatUserId($request);

        if (preg_match('/^PHC[0-9]/', $identity)) {
            Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))->get(env('THERAPIST_SERVICE_URL') . '/push-notification', [
                ...$request->except('sender_chat_user_id'),
                'sender_chat_user_id' => $senderChatUserId,
            ]);
        }

        if (preg_match('/^P[0-9]/', $identity)) {
            $user = User::where('identity', $identity)->firstOrFail();

            if ($user) {
                $body = $request->input('body');

                // Only fetch translations when needed: it's an extra HTTP call that delays the push (e.g. call pushes).
                if ($request->boolean('translatable')) {
                    // The patient's language, not that of the backend user forwarding the push.
                    $translations = TranslationHelper::getRecipientTranslations($user->language_id);
                    $body = $translations[$body] ?? $body;
                }

                // Every device the patient is signed in on gets it.
                foreach ($user->devices as $device) {
                    event(new PodcastNotificationEvent($device->fcm_token, $id, $rid, $title, $body, $device->voip_token, $user, $senderChatUserId));
                }

                return ['success' => true];
            }
        }
    }

    /**
     * The chat user who sent the message, whose room a call start joins. Another service forwarding the push
     * (as the backend user) passes on who sent it to them; nobody else can name the sender.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return string|null
     */
    private function senderChatUserId(Request $request): ?string
    {
        $user = Auth::user();

        if (!$user) {
            return null;
        }

        $backendUsername = env('KEYCLOAK_BACKEND_USERNAME');

        // Patients often have no email: an unset username mustn't make them the backend
        if (filled($backendUsername) && $user->email === $backendUsername) {
            return $request->get('sender_chat_user_id');
        }

        return $user->chat_user_id;
    }
}
