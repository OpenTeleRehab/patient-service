<?php

namespace App\Helpers;

use Exception;
use Illuminate\Support\Facades\Log;

class AccountDisabledPush
{
    /**
     * @param string|null $fcmToken
     *
     * @return void
     */
    public function send(?string $fcmToken): void
    {
        if (!$fcmToken) {
            return;
        }

        try {
            $this->deliver($this->message($fcmToken));
        } catch (Exception $e) {
            // The account is already refused: the app signs out at its next request.
            Log::warning('Account disabled push failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Data only, so nothing is shown by the system: the app checks the account and tells the user itself.
     *
     * @param string $fcmToken
     *
     * @return array
     */
    public function message(string $fcmToken): array
    {
        return [
            'token' => $fcmToken,
            'data' => ['event_type' => 'account_disabled'],
            'apns' => [
                'headers' => [
                    'apns-push-type' => 'background',
                    'apns-priority' => '5',
                ],
                'payload' => [
                    'aps' => ['content-available' => 1],
                ],
            ],
            'android' => [
                'priority' => 'high',
            ],
        ];
    }

    /**
     * @param array $message
     *
     * @return void
     * @throws Exception
     */
    protected function deliver(array $message): void
    {
        FirebaseService::send($message);
    }
}
