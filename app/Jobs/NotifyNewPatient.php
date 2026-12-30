<?php

namespace App\Jobs;

use App\Models\Forwarder;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

/**
 * Notifies therapists/PHC workers that they are invited to a patient. Queued so that saving the patient doesn't wait
 * for it.
 */
class NotifyNewPatient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Not repeated: when only the answer was lost, they would be notified twice. The invitation is there either way.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * @var bool
     */
    public $deleteWhenMissingModels = true;

    /**
     * @param \App\Models\User $patient
     * @param int[] $therapistIds
     */
    public function __construct(public User $patient, public array $therapistIds)
    {
    }

    /**
     * @return void
     */
    public function handle(): void
    {
        Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->post(env('THERAPIST_SERVICE_URL') . '/therapist/new-patient-notification', [
                'therapist_ids' => $this->therapistIds,
                'patient_first_name' => $this->patient->first_name,
                'patient_last_name' => $this->patient->last_name,
            ])
            ->throw();
    }
}
