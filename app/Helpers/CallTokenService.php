<?php

namespace App\Helpers;

use Twilio\Jwt\AccessToken;
use Twilio\Jwt\Grants\VideoGrant;

/**
 * Twilio Video access tokens for calls. A call's room is named after the caller's Rocket.Chat user id.
 *
 * The same token goes to `get-call-access-token` and, as `call_token`, in the iOS VoIP push for a call start:
 * there, a patient answering on the lock screen has no API session to fetch one with. A Video grant can't
 * forbid video; the app keeps the camera off on such a call.
 *
 * @package App\Helpers
 */
class CallTokenService
{
    public const DEFAULT_TTL = 3600;

    // Only used to connect while the call rings (60 s); a connected call outlives its token.
    public const PUSH_TTL = 120;

    /**
     * @param \App\Models\User $user Whoever joins with the token.
     * @param string|null $room
     * @param int $ttl
     *
     * @return string
     */
    public function create($user, ?string $room, int $ttl = self::DEFAULT_TTL): string
    {
        $token = new AccessToken(
            (string) config('services.twilio.account_sid'),
            (string) config('services.twilio.api_key'),
            (string) config('services.twilio.api_key_secret'),
            $ttl,
            self::identity($user),
        );

        $videoGrant = new VideoGrant();
        $videoGrant->setRoom($room);
        $token->addGrant($videoGrant);

        return $token->toJWT();
    }

    /**
     * How a participant is named in the room: the apps and the web app read the name from it.
     *
     * @param \App\Models\User $user
     *
     * @return string
     */
    public static function identity($user): string
    {
        return $user['identity'] . '###' . $user['country_id'] . '###' . $user['last_name'] . ' ' . $user['first_name'];
    }

    /**
     * Whether `$rid` is the direct room of exactly these two chat users. Rooms from before Rocket.Chat 8 are named
     * after both ids joined; newer ones have an opaque id, so Rocket.Chat is asked who is in them.
     *
     * @param string|null $rid
     * @param string|null $chatUserId
     * @param string|null $otherChatUserId
     *
     * @return bool
     */
    public static function isDirectRoomOf(?string $rid, ?string $chatUserId, ?string $otherChatUserId): bool
    {
        if (blank($rid) || blank($chatUserId) || blank($otherChatUserId) || $chatUserId === $otherChatUserId) {
            return false;
        }

        if ($rid === $chatUserId . $otherChatUserId || $rid === $otherChatUserId . $chatUserId) {
            return true;
        }

        $roomUserIds = RocketChatHelper::getDirectRoomUserIds($rid);
        $expectedUserIds = [$chatUserId, $otherChatUserId];
        sort($roomUserIds);
        sort($expectedUserIds);

        return $roomUserIds === $expectedUserIds;
    }
}
