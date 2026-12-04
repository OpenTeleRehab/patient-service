<?php

namespace App\Exports;

use App\Helpers\PatientExportHelper;
use App\Helpers\RocketChatHelper;
use App\Helpers\TranslationHelper;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Mpdf\Output\Destination;

/**
 * The chats of a patient's data export: a PDF per chat, and a folder named after it with the chat's attachments.
 */
class PatientChatsExport
{
    /**
     * Seconds after which no more chats or attachments are fetched, for an export built while the app waits. The gateway
     * drops the whole download at 300 s, so this leaves time to finish the request under way, render the PDFs and send
     * the zip.
     */
    const TIME_LIMIT = 180;

    /**
     * @var \App\Models\User
     */
    private $user;

    /**
     * @var string
     */
    private $timezone;

    /**
     * Attachments are streamed to disk and added from there: ZipArchive holds added strings in memory until close(),
     * and a chat with videos ran out of memory.
     *
     * @var string[]
     */
    private $attachmentFiles = [];

    /**
     * @var int Unix timestamp
     */
    private $deadline;

    /**
     * The time limit starts here, so create it when the export starts: the rest of the export counts towards it too.
     *
     * @param \App\Models\User $user
     * @param string $timezone
     * @param int $timeLimit In seconds
     */
    public function __construct(User $user, $timezone, $timeLimit = self::TIME_LIMIT)
    {
        $this->user = $user;
        $this->timezone = $timezone;
        $this->deadline = now()->getTimestamp() + $timeLimit;
    }

    /**
     * Rocket.Chat failing or being slow, or a chat that can't be rendered, doesn't fail the export, so the patient still
     * gets the rest of their data: a text file in the zip then says that chats are missing.
     *
     * @param \ZipArchive $zip
     * @param string $root The folder of the zip to add the chats to, with a trailing slash.
     *
     * @return void
     */
    public function addTo(\ZipArchive $zip, $root)
    {
        if (!$this->user->chat_password) {
            // No chat account, so no chats.
            return;
        }

        try {
            // Use the rooms from Rocket.Chat: users.chat_rooms can miss rooms (e.g. after a transfer).
            $patient = RocketChatHelper::getUser($this->user->identity, $this->deadline);
            $rooms = RocketChatHelper::getDirectRooms($this->user, $this->deadline);
        } catch (\Throwable $e) {
            report($e);
            $this->addUnavailableNotice($zip, $root);

            return;
        }

        $isChatMissing = false;
        foreach ($rooms as $room) {
            $therapistUsername = collect($room['usernames'] ?? [])->first(fn ($username) => $username !== $this->user->identity);
            if (!$therapistUsername) {
                continue;
            }

            if ($this->timeLeft() <= 0) {
                Log::warning('Patient export: ran out of time for the chats of user ' . $this->user->id);
                $isChatMissing = true;
                break;
            }

            try {
                $messages = RocketChatHelper::getMessages($this->user, $room['_id'], $this->deadline);
                $therapist = PatientExportHelper::chatPartner($therapistUsername, $this->deadline);
            } catch (\Throwable $e) {
                report($e);
                $isChatMissing = true;
                continue;
            }

            $chatName = 'chat-' . strtolower(str_replace(' ', '-', PatientExportHelper::zipName($therapist['name'])));
            if ($zip->locateName($root . $chatName . '.pdf') !== false) {
                // Two therapists can share a name; don't overwrite the earlier chat.
                $chatName .= '-' . strtolower($therapistUsername);
            }

            $messages = $this->addAttachments($zip, $root . $chatName . '/', $messages);

            try {
                $chatExport = new ChatExport($messages, $patient, $therapist, $this->timezone, $this->user->language_id);
                $zip->addFromString($root . $chatName . '.pdf', $chatExport->Output($chatName . '.pdf', Destination::STRING_RETURN));
            } catch (\Throwable $e) {
                report($e);
                $isChatMissing = true;
            }
        }

        if ($isChatMissing) {
            $this->addUnavailableNotice($zip, $root);
        }
    }

    /**
     * To call once the zip is closed, and not before: that's when it reads the attachments.
     *
     * @return void
     */
    public function deleteTemporaryFiles()
    {
        foreach ($this->attachmentFiles as $attachmentFile) {
            @unlink($attachmentFile);
        }
        $this->attachmentFiles = [];
    }

    /**
     * @return int Seconds, 0 or less once the time is up.
     */
    private function timeLeft()
    {
        return $this->deadline - now()->getTimestamp();
    }

    /**
     * @param \ZipArchive $zip
     * @param string $root
     *
     * @return void
     */
    private function addUnavailableNotice(\ZipArchive $zip, $root)
    {
        $zip->addFromString(
            $root . 'chats-unavailable.txt',
            TranslationHelper::getTranslations($this->user->language_id)['user.download_my_data.chats_unavailable']
                ?? 'Some or all of your chats could not be included in this download. Please try again later.'
        );
    }

    /**
     * @param \ZipArchive $zip
     * @param string $folder
     * @param array $messages
     *
     * @return array The messages, with `file.is_missing` set on those whose attachment isn't in the zip.
     */
    private function addAttachments(\ZipArchive $zip, $folder, $messages)
    {
        foreach ($messages as $index => $message) {
            if (!isset($message['file'])) {
                continue;
            }

            $timeLeft = $this->timeLeft();
            $downloadedFile = $timeLeft > 0 ? PatientExportHelper::downloadChatFile($message['file']['_id'], $timeLeft) : null;
            if ($downloadedFile === null) {
                $messages[$index]['file']['is_missing'] = true;
                continue;
            }

            $this->attachmentFiles[] = $downloadedFile;
            $attachmentName = PatientExportHelper::zipName($message['file']['name'] ?? '') ?: $message['file']['_id'];
            $attachment = $folder . $attachmentName;
            if ($zip->locateName($attachment) !== false) {
                $attachment = $folder . $message['file']['_id'] . '_' . $attachmentName;
            }
            if (!$zip->addFile($downloadedFile, $attachment)) {
                Log::warning('Patient export: could not add chat file ' . $message['file']['_id'] . ' to the zip: ' . $zip->getStatusString());
                $messages[$index]['file']['is_missing'] = true;
            }
        }

        return $messages;
    }
}
