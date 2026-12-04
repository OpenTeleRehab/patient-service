<?php

namespace App\Helpers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\Forwarder;
use App\Helpers\CryptHelper;

define('ROCKET_CHAT_LOGIN_URL', env('ROCKET_CHAT_URL') . '/api/v1/login');
define('ROCKET_CHAT_LOGOUT_URL', env('ROCKET_CHAT_URL') . '/api/v1/logout');
define('ROCKET_CHAT_CREATE_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.create');
define('ROCKET_CHAT_UPDATE_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.update');
define('ROCKET_CHAT_DELETE_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.delete');
define('ROCKET_CHAT_DELETE_MESSAGE_URL', env('ROCKET_CHAT_URL') . '/api/v1/rooms.cleanHistory');
define('ROCKET_CHAT_CREATE_ROOM_URL', env('ROCKET_CHAT_URL') . '/api/v1/im.create');
define('ROCKET_CHAT_GET_MESSAGES_URL', env('ROCKET_CHAT_URL') . '/api/v1/im.messages');
define('ROCKET_CHAT_LIST_DIRECT_ROOMS_URL', env('ROCKET_CHAT_URL') . '/api/v1/im.list');
define('ROCKET_CHAT_GET_COUNTER_URL', env('ROCKET_CHAT_URL') . '/api/v1/im.counters');
define('ROCKET_CHAT_GET_ROOM_URL', env('ROCKET_CHAT_URL') . '/api/v1/rooms.info');
define('ROCKET_CHAT_GET_ADMIN_ROOM_URL', env('ROCKET_CHAT_URL') . '/api/v1/rooms.adminRooms.getRoom');
define('ROCKET_CHAT_GET_USER_URL', env('ROCKET_CHAT_URL') . '/api/v1/users.info');

class RocketChatHelper
{
    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/authentication/login
     * @param string $username
     * @param string $password
     * @param int|null $deadline See timeout()
     *
     * @return array
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function login($username, $password, $deadline = null)
    {
        $response = Http::asJson()->timeout(self::timeout($deadline))->post(ROCKET_CHAT_LOGIN_URL, [
            'user' => $username,
            'password' => $password
        ]);
        if ($response->successful()) {
            $result = $response->json();
            return [
                'userId' => $result['data']['userId'],
                'authToken' => $result['data']['authToken'],
            ];
        }
        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/authentication/logout
     * @param string $userId
     * @param string $authToken
     * @param int|null $deadline See timeout()
     *
     * @return bool
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function logout($userId, $authToken, $deadline = null)
    {
        $response = Http::asJson()->withHeaders([
            'X-Auth-Token' => $authToken,
            'X-User-Id' => $userId,
        ])->asJson()->timeout(self::timeout($deadline))->post(ROCKET_CHAT_LOGOUT_URL);
        if ($response->successful()) {
            return true;
        }

        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/users/create
     * @param array $payload
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function createUser($payload)
    {
        $response = Http::withHeaders([
            'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
            'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
        ])->asJson()->post(ROCKET_CHAT_CREATE_USER_URL, $payload);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'] ? $result['user']['_id'] : null;
        }

        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/users/update
     * @param string $userId
     * @param array $data
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function updateUser($userId, $data)
    {
        $payload = [
            'userId' => $userId,
            'data' => $data
        ];

        try {
            $response = Http::withHeaders([
                'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
                'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
                'X-2fa-Code' => hash('sha256', getenv('ROCKET_CHAT_ADMIN_PASSWORD')),
                'X-2fa-Method' => 'password'
            ])->asJson()->post(ROCKET_CHAT_UPDATE_USER_URL, $payload);

            $json = $response->json();

            if (!$response->successful()) {
                if (!empty($json['errorType']) && $json['errorType'] === 'error-invalid-user') {
                    Log::info("RocketChat userId '{$userId}' not found. Skipping update.");
                    return false;
                }
                $response->throw();
            }

            return $json['success'] ?? false;
        } catch (\Exception $e) {
            Log::error("RocketChat exception for userId '{$userId}': " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/users/delete
     * @param string $userId
     *
     * @return bool|mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function deleteUser($userId)
    {
        $response = Http::withHeaders([
            'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
            'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
            'X-2fa-Code' => hash('sha256', getenv('ROCKET_CHAT_ADMIN_PASSWORD')),
            'X-2fa-Method' => 'password'
        ])->asJson()->post(ROCKET_CHAT_DELETE_USER_URL, ['userId' => $userId, 'confirmRelinquish' => true]);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'];
        }

        $response->throw();
    }

    /**
     * @param string $chat_room
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function deleteMessages($chat_room)
    {
        $payload = [
            'roomId' => $chat_room,
            'latest' => Carbon::now()->subYears(1),
            'oldest' => Carbon::now()->subYears(5)
        ];

        $response = Http::withHeaders([
            'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
            'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
        ])->asJson()->post(ROCKET_CHAT_DELETE_MESSAGE_URL, $payload);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'];
        }

        $response->throw();
    }

    /**
     * @see https://docs.rocket.chat/api/rest-api/methods/im/messages
     * @param int $therapist_id The therapist ID
     * @param string $patient_identity   The patient identity
     *
     * @return mixed|null
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function createChatRoom($therapist_id, $patient_identity)
    {
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
                                'id' => $therapist_id,
                            ]);
        $therapist = $response->json();
        $therapistAuth = self::login($therapist['identity'], CryptHelper::decrypt($therapist['chat_password']));
        $authToken = $therapistAuth['authToken'];
        $userId = $therapistAuth['userId'];
        $response = Http::withHeaders([
            'X-Auth-Token' => $authToken,
            'X-User-Id' => $userId,
        ])->asJson()->post(ROCKET_CHAT_CREATE_ROOM_URL, ['username' => $patient_identity]);

        // Always logout to clear local login token on completion.
        self::logout($userId, $authToken);

        if ($response->successful()) {
            $result = $response->json();
            return $result['success'] ? $result['room']['rid'] : null;
        }

        $response->throw();
    }

    /**
     * @param \App\Models\User $user
     * @param string $chat_room
     * @param int|null $deadline See timeout()
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function getMessages($user, $chat_room, $deadline = null)
    {
        $userAuth = self::login($user->identity, CryptHelper::decrypt($user->chat_password), $deadline);
        $authToken = $userAuth['authToken'];
        $userId = $userAuth['userId'];

        try {
            return self::getAllPages($authToken, $userId, ROCKET_CHAT_GET_MESSAGES_URL, ['roomId' => $chat_room], 'messages', $deadline);
        } finally {
            self::clearLogin($userId, $authToken, $deadline);
        }
    }

    /**
     * Get all direct message rooms of the user from Rocket.Chat.
     *
     * @param \App\Models\User $user
     * @param int|null $deadline See timeout()
     *
     * @return array
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function getDirectRooms($user, $deadline = null)
    {
        $userAuth = self::login($user->identity, CryptHelper::decrypt($user->chat_password), $deadline);
        $authToken = $userAuth['authToken'];
        $userId = $userAuth['userId'];

        try {
            return self::getAllPages($authToken, $userId, ROCKET_CHAT_LIST_DIRECT_ROOMS_URL, [], 'ims', $deadline);
        } finally {
            self::clearLogin($userId, $authToken, $deadline);
        }
    }

    /**
     * Logs out once something was read, to clear the login token. Failing to is only logged: thrown from a finally, it
     * would discard what was read, or hide why reading failed.
     *
     * @param string $userId
     * @param string $authToken
     * @param int|null $deadline See timeout()
     *
     * @return void
     */
    private static function clearLogin($userId, $authToken, $deadline)
    {
        try {
            self::logout($userId, $authToken, $deadline);
        } catch (\Throwable $e) {
            Log::warning('Rocket.Chat: could not log out user ' . $userId . ': ' . $e->getMessage());
        }
    }

    /**
     * Fetch every page of a paginated Rocket.Chat list endpoint.
     *
     * @param string $authToken
     * @param string $userId
     * @param string $url
     * @param array $params
     * @param string $key
     * @param int|null $deadline See timeout(). Pages still to fetch by then make it throw.
     *
     * @return array
     * @throws \Illuminate\Http\Client\RequestException
     */
    private static function getAllPages($authToken, $userId, $url, $params, $key, $deadline = null)
    {
        $items = [];
        $offset = 0;
        $count = 100;

        do {
            if ($deadline !== null && now()->getTimestamp() >= $deadline) {
                throw new \RuntimeException('Rocket.Chat: ran out of time reading ' . $url);
            }

            $result = Http::withHeaders([
                'X-Auth-Token' => $authToken,
                'X-User-Id' => $userId,
            ])->asJson()->timeout(self::timeout($deadline))->get($url, array_merge($params, ['offset' => $offset, 'count' => $count]))
                ->throw()
                ->json();

            $page = $result[$key] ?? [];
            $items = array_merge($items, $page);
            $offset += count($page);
            $total = $result['total'] ?? $offset;
        } while (!empty($page) && $offset < $total);

        return $items;
    }

    /**
     * The seconds a request may take: 30 (Laravel's default), or less when the deadline is closer. At least 5, so that
     * a login is still cleared after the deadline.
     *
     * @param int|null $deadline Unix timestamp, or null for no deadline.
     *
     * @return int
     */
    private static function timeout($deadline)
    {
        return $deadline === null ? 30 : max(5, min(30, $deadline - now()->getTimestamp()));
    }

    /**
     * @param \App\Models\User $user
     * @param string $chat_room
     *
     * @return mixed|void
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function getUnreadMessages($user, $chat_room)
    {
        $userAuth = self::login($user->identity, CryptHelper::decrypt($user->chat_password));
        $authToken = $userAuth['authToken'];
        $userId = $userAuth['userId'];

        $response = Http::withHeaders([
            'X-Auth-Token' => $authToken,
            'X-User-Id' => $userId
        ])->asJson()->get(ROCKET_CHAT_GET_COUNTER_URL, ['roomId' => $chat_room]);

        // Always logout to clear local login token on completion.
        self::logout($userId, $authToken);

        if ($response->successful()) {
            $result = $response->json();
            return $result['messages'];
        }

        $response->throw();
    }

    /**
     * @param \App\Models\User $user
     * @param string $room_id
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function getRoom($user, $room_id)
    {
        $userAuth = self::login($user->identity, CryptHelper::decrypt($user->chat_password));
        $authToken = $userAuth['authToken'];
        $userId = $userAuth['userId'];

        $response = Http::withHeaders([
            'X-Auth-Token' => $authToken,
            'X-User-Id' => $userId,
        ])->asJson()->get(ROCKET_CHAT_GET_ROOM_URL, ['roomId' => $room_id]);

        // Always logout to clear local login token on completion.
        self::logout($userId, $authToken);

        if ($response->successful()) {
            $usernames = $response->json()['room']['usernames'];

            return [
                'patient_username' => strpos($usernames[0], 'P') !== false ? $usernames[0] : $usernames[1],
                'therapist_username' => strpos($usernames[0], 'T') !== false ? $usernames[0] : $usernames[1]
            ];
        }

        $response->throw();
    }

    /**
     * @param string $username
     * @param int|null $deadline See timeout()
     *
     * @return mixed
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function getUser($username, $deadline = null)
    {
        $response = Http::withHeaders([
            'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
            'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
        ])->asJson()->timeout(self::timeout($deadline))->get(ROCKET_CHAT_GET_USER_URL, ['username' => $username]);

        if ($response->successful()) {
            $result = $response->json();
            return $result['user'];
        }

        $response->throw();
    }

    /**
     * The chat user ids of a direct room, looked up as the admin. Used while sending a call's push, so it answers
     * quickly and never throws: empty when it isn't a direct room or Rocket.Chat can't say.
     *
     * @param string $room_id
     *
     * @return array
     */
    public static function getDirectRoomUserIds($room_id)
    {
        try {
            $response = Http::withHeaders([
                'X-Auth-Token' => getenv('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
                'X-User-Id' => getenv('ROCKET_CHAT_ADMIN_USER_ID'),
            ])->connectTimeout(1)->timeout(2)->asJson()->get(ROCKET_CHAT_GET_ADMIN_ROOM_URL, ['rid' => $room_id]);
        } catch (\Throwable $e) {
            Log::error('Rocket.Chat room lookup failed', ['rid' => $room_id, 'error' => $e->getMessage()]);

            return [];
        }

        $room = $response->successful() ? $response->json() : null;

        return ($room['t'] ?? null) === 'd' ? ($room['uids'] ?? []) : [];
    }
}
