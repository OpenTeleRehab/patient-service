<?php

namespace App\Listeners;

use App\Events\PodcastNotificationEvent;
use App\Helpers\ApnsService;
use App\Helpers\CallTokenService;
use App\Helpers\FirebaseService;
use App\Models\Device;
use App\Models\Message;
use Exception;
use Illuminate\Support\Facades\Log;

class SendPodcastNotification
{
    /**
     * Handle the event.
     *
     * @param PodcastNotificationEvent $event
     * @throws Exception
     */
    public function handle(PodcastNotificationEvent $event)
    {
        // An iOS device with a VoIP token rings from that push; the silent FCM one would ring it a second
        // time. FCM still goes when APNs didn't take it, so the call can ring the old way.
        if ($this->sendVoipCall($event)) {
            return;
        }

        // Every call status goes as data: the app handles it (an ended or busy one takes the call off the system
        // call screen), and as an alert iOS showed the raw status, also with the app open.
        if (Message::isCallMessage($event->body)) {
            $message = [
                'token' => $event->token,
                'data' => [
                    '_id' => $event->id,
                    'rid' => $event->rid,
                    'title' => $event->title,
                    'body' => $event->body,
                    'channelId' => 'fcm_call_channel',
                ],
                'apns' => [
                    'headers' => [
                        'apns-expiration' => (string) (time() + 60), // iOS expire time (unix timestamp)
                        'apns-push-type' => 'background',
                        'apns-priority' => '5',
                        'apns-topic' => '',
                    ],
                    'payload' => [
                        'aps' => [
                            'badge' => 1,
                            'content-available' => 1,
                            'mutable-content' => 1,
                        ],
                    ],
                ],
                'android' => [
                    'ttl' => '60s', // expires in 60 seconds
                    'priority' => 'high',
                ],
            ];
        } else {
            $message = [
                'token' => $event->token,
                'notification' => [
                    'title' => $event->title,
                    'body' => $event->body,
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'badge' => 1,
                        ]
                    ],
                ]
            ];

            // The room the app opens when the notification is tapped. Never add a `body` here: store versions of the
            // old app take a push whose data has one as an incoming call.
            if (filled($event->rid)) {
                $message['data'] = [
                    'event_type' => 'chat_message',
                    'rid' => (string) $event->rid,
                ];
            }
        }

        $this->sendFcm($message);
    }

    /**
     * @param PodcastNotificationEvent $event
     *
     * @return bool Whether APNs accepted a VoIP push for the call.
     */
    private function sendVoipCall(PodcastNotificationEvent $event): bool
    {
        if (!$event->voipToken || !ApnsService::isCallStart($event->body)) {
            return false;
        }

        $data = [
            '_id' => $event->id,
            'rid' => $event->rid,
            'title' => $event->title,
            'body' => $event->body,
        ];
        $callToken = $this->callToken($event);

        if ($callToken !== null) {
            $data['call_token'] = $callToken;
        }

        $result = app(ApnsService::class)->sendCall($event->voipToken, $data);

        if ($result === ApnsService::RESULT_INVALID_TOKEN) {
            Device::where('voip_token', $event->voipToken)->update(['voip_token' => null]);
        }

        return $result === ApnsService::RESULT_SENT;
    }

    /**
     * A token to join the call with straight from the lock screen, where the app has no session to fetch one. Only
     * for a real call between the two: the sender and the recipient must be the two users of the room `rid`.
     *
     * @param PodcastNotificationEvent $event
     *
     * @return string|null
     */
    private function callToken(PodcastNotificationEvent $event): ?string
    {
        $recipient = $event->recipient;

        if (!$recipient || !CallTokenService::isDirectRoomOf($event->rid, $event->senderChatUserId, $recipient->chat_user_id)) {
            Log::warning('VoIP push sent without a call token: sender and recipient are not the users of the room', [
                'rid' => $event->rid,
                'sender_chat_user_id' => $event->senderChatUserId,
                'recipient_id' => $recipient?->id,
            ]);

            return null;
        }

        try {
            return app(CallTokenService::class)->create($recipient, $event->senderChatUserId, CallTokenService::PUSH_TTL);
        } catch (\Throwable $e) {
            Log::error('VoIP push sent without a call token: it could not be made', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param array $message
     *
     * @return void
     * @throws Exception
     */
    protected function sendFcm(array $message)
    {
        FirebaseService::send($message);
    }
}
