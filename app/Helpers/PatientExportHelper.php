<?php

namespace App\Helpers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pieces of the patient data export (PatientController::export) that don't need the zip.
 */
class PatientExportHelper
{
    /**
     * The zone chat times are shown in. An unknown zone made Carbon throw while rendering a chat, failing the whole
     * export. Phones still send older names (Asia/Saigon, Asia/Calcutta) that PHP built on the system's tzdata
     * doesn't know, so those are mapped to their current name through ICU before falling back to the app's zone.
     *
     * @param mixed $timezone
     *
     * @return string
     */
    public static function timezone($timezone)
    {
        if (!is_string($timezone) || $timezone === '') {
            return config('app.timezone');
        }

        $candidates = [$timezone];
        if (method_exists(\IntlTimeZone::class, 'getIanaID')) {
            $candidates[] = \IntlTimeZone::getIanaID($timezone);
        }

        foreach (array_filter($candidates) as $candidate) {
            try {
                return (new \DateTimeZone($candidate))->getName();
            } catch (\Exception $e) {
                // Try the next name
            }
        }

        // It comes from the request: quoted and cut short, so line breaks in it can't fake log lines.
        Log::info('Patient export: unknown timezone ' . json_encode(substr($timezone, 0, 64), JSON_INVALID_UTF8_SUBSTITUTE));

        return config('app.timezone');
    }

    /**
     * The other user of a chat. One no longer in Rocket.Chat (deleted, say) still has their messages in the room:
     * they're named by username rather than failing the patient's whole export.
     *
     * @param string $username
     * @param int|null $deadline Unix timestamp the lookup should be done by.
     *
     * @return array
     */
    public static function chatPartner($username, $deadline = null)
    {
        try {
            $user = RocketChatHelper::getUser($username, $deadline);
        } catch (RequestException $e) {
            Log::warning('Patient export: chat user ' . $username . ' not found: ' . $e->getMessage());
            $user = null;
        }

        return [
            'name' => ($user['name'] ?? null) ?: $username,
            'username' => $user['username'] ?? $username,
        ];
    }

    /**
     * Streams a chat attachment to a temporary file. The admin login goes in headers: in the query string it ended
     * up in Rocket.Chat's and proxies' access logs. The time limit covers the whole transfer; connecting gets 10 s.
     *
     * @param string $fileId
     * @param int $timeout In seconds, at least 1: 0 would mean no limit.
     *
     * @return string|null The temporary file, or null when it couldn't be downloaded.
     */
    public static function downloadChatFile($fileId, $timeout)
    {
        $path = tempnam(sys_get_temp_dir(), 'chat_file_');
        if ($path === false) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'X-User-Id' => config('services.rocket_chat.admin_user_id'),
                'X-Auth-Token' => config('services.rocket_chat.admin_auth_token'),
            ])
                ->connectTimeout(10)
                ->timeout($timeout)
                ->sink($path)
                ->get(config('services.rocket_chat.url') . '/file-upload/' . rawurlencode($fileId) . '/' . rawurlencode($fileId));

            if ($response->successful()) {
                return $path;
            }

            Log::warning('Chat export: could not download file ' . $fileId . ': HTTP ' . $response->status());
        } catch (ConnectionException $e) {
            Log::warning('Chat export: could not download file ' . $fileId . ': ' . $e->getMessage());
        }

        @unlink($path);

        return null;
    }

    /**
     * Make a string safe to use as a file/folder name inside a zip.
     *
     * @param string|null $name
     *
     * @return string
     */
    public static function zipName($name)
    {
        return trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '_', (string) $name), " ._");
    }
}
