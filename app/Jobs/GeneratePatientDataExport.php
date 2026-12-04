<?php

namespace App\Jobs;

use App\Enums\ExportStatus;
use App\Exports\PatientDataZip;
use App\Models\PatientDataExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Queued because it can take minutes, during which the app would get no data and give up.
 */
class GeneratePatientDataExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Seconds after which no more chats or attachments are fetched; see PatientChatsExport::TIME_LIMIT.
     */
    const CHAT_TIME_LIMIT = 600;

    /**
     * In seconds. The queue's retry_after must be longer, or a second worker starts the job while it's running.
     *
     * @var int
     */
    public $timeout = 900;

    /**
     * The app shows that it failed, and the patient can start another.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * @var bool
     */
    public $deleteWhenMissingModels = true;

    /**
     * @param \App\Models\PatientDataExport $export
     */
    public function __construct(public PatientDataExport $export)
    {
    }

    /**
     * @return void
     * @throws \Throwable
     */
    public function handle(): void
    {
        $user = $this->export->user;

        if (!$user) {
            // The account was deleted in the meantime.
            $this->export->update(['status' => ExportStatus::FAILED]);

            return;
        }

        Storage::makeDirectory(PatientDataExport::FOLDER);
        (new PatientDataZip($user, $this->export->timezone, self::CHAT_TIME_LIMIT))->writeTo($this->export->path());

        $this->export->update(['status' => ExportStatus::SUCCESS]);
    }

    /**
     * Also called when the job timed out or its worker was killed.
     *
     * @param \Throwable|null $exception
     *
     * @return void
     */
    public function failed(?\Throwable $exception): void
    {
        $this->export->update(['status' => ExportStatus::FAILED]);
        $this->export->deleteFile();
    }
}
