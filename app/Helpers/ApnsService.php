<?php

namespace App\Helpers;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends iOS VoIP (PushKit) pushes straight to APNs: FCM can't send them.
 *
 * Only for call starts. iOS requires the app to show a CallKit call for every VoIP push it
 * receives, and stops delivering them to an app that doesn't.
 *
 * @package App\Helpers
 */
class ApnsService
{
    public const RESULT_SENT = 'sent';
    public const RESULT_INVALID_TOKEN = 'invalid_token';
    public const RESULT_FAILED = 'failed';

    public const CALL_START_STATUSES = [
        'jitsi_call_audio_started',
        'jitsi_call_video_started',
    ];

    private const HOSTS = [
        'production' => 'https://api.push.apple.com',
        'development' => 'https://api.sandbox.push.apple.com',
    ];

    // APNs rejects a provider token older than an hour and one refreshed more often than every 20 minutes.
    private const TOKEN_TTL = 3000;

    /**
     * @param string|null $body
     *
     * @return bool
     */
    public static function isCallStart(?string $body): bool
    {
        return in_array($body, self::CALL_START_STATUSES, true);
    }

    /**
     * @return bool
     */
    public function isConfigured(): bool
    {
        return filled(config('services.apns.key_id'))
            && filled(config('services.apns.team_id'))
            && filled(config('services.apns.key'))
            && filled(config('services.apns.bundle_id'));
    }

    /**
     * Never throws: the caller's call must go ahead whatever APNs answers.
     *
     * @param string $voipToken
     * @param array $data The call message's `_id`, `rid`, `title` (caller name) and `body` (call status), and
     *                    optionally `call_token` (CallTokenService). Never log it: the token joins the call.
     *
     * @return string One of the RESULT_* constants.
     */
    public function sendCall(string $voipToken, array $data): string
    {
        if (!$this->isConfigured()) {
            return self::RESULT_FAILED;
        }

        try {
            $response = Http::withOptions(['version' => 2.0])
                ->connectTimeout(3)
                ->timeout(5)
                ->withToken($this->providerToken(), 'bearer')
                ->withHeaders([
                    'apns-push-type' => 'voip',
                    'apns-topic' => config('services.apns.bundle_id') . '.voip',
                    'apns-priority' => '10',
                    // A call that can't ring now mustn't ring later.
                    'apns-expiration' => '0',
                ])
                ->post($this->host() . '/3/device/' . $voipToken, $this->payload($data));
        } catch (Throwable $e) {
            Log::error('APNs VoIP push failed', ['error' => $e->getMessage()]);

            return self::RESULT_FAILED;
        }

        if ($response->successful()) {
            return self::RESULT_SENT;
        }

        $reason = $response->json('reason');

        // Only 410 proves the token is dead. BadDeviceToken also means a token sent to the wrong APNs
        // environment (sandbox vs production), so clearing on it would wipe valid tokens on a misconfigured server.
        if ($response->status() === 410) {
            Log::info('APNs VoIP token no longer valid', ['status' => $response->status(), 'reason' => $reason]);

            return self::RESULT_INVALID_TOKEN;
        }

        if (in_array($reason, ['ExpiredProviderToken', 'InvalidProviderToken'], true)) {
            Cache::forget($this->tokenCacheKey());
        }

        Log::error('APNs VoIP push failed', [
            'status' => $response->status(),
            'reason' => $reason,
            'environment' => config('services.apns.environment'),
        ]);

        return self::RESULT_FAILED;
    }

    /**
     * The app reads these fields only. No `aps`: the app shows the call itself (CallKit).
     *
     * @param array $data
     *
     * @return array
     */
    private function payload(array $data): array
    {
        $payload = [
            '_id' => $data['_id'] ?? null,
            'rid' => $data['rid'] ?? null,
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
        ];

        if (filled($data['call_token'] ?? null)) {
            $payload['call_token'] = $data['call_token'];
        }

        return $payload;
    }

    /**
     * @return string
     */
    private function host(): string
    {
        $environment = config('services.apns.environment');

        // Apple calls the development server "sandbox", so accept that name too.
        if ($environment === 'sandbox') {
            $environment = 'development';
        }

        if (!isset(self::HOSTS[$environment])) {
            Log::warning('Unknown APNS_ENVIRONMENT, using production', ['environment' => $environment]);

            return self::HOSTS['production'];
        }

        return self::HOSTS[$environment];
    }

    /**
     * @return string
     */
    private function tokenCacheKey(): string
    {
        return 'apns_provider_token_' . config('services.apns.key_id');
    }

    /**
     * @return string
     */
    private function providerToken(): string
    {
        return Cache::remember($this->tokenCacheKey(), self::TOKEN_TTL, function () {
            return JWT::encode(
                ['iss' => config('services.apns.team_id'), 'iat' => time()],
                $this->privateKey(),
                'ES256',
                config('services.apns.key_id'),
            );
        });
    }

    /**
     * `APNS_KEY` is the .p8 key's contents (newlines may be written as `\n`), or its path relative to `storage/`.
     *
     * @return string
     */
    private function privateKey(): string
    {
        $key = trim(config('services.apns.key'));

        if (str_starts_with($key, '-----BEGIN')) {
            return str_replace('\n', "\n", $key);
        }

        $path = str_starts_with($key, '/') ? $key : storage_path($key);

        if (!is_readable($path)) {
            throw new \RuntimeException("APNs key file not found at: {$path}");
        }

        return file_get_contents($path);
    }
}
