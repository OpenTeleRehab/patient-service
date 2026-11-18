<?php

namespace App\Jobs;

use App\Helpers\AccountDisabledPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Queued because accounts can be deleted in bulk: each push may wait up to 10 s for FCM, which would time out the
 * request deleting them.
 */
class SendAccountDisabledPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * The app also signs out at its next request, so a failed push isn't worth repeating.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * @param string $fcmToken
     */
    public function __construct(public string $fcmToken)
    {
    }

    /**
     * @param \App\Helpers\AccountDisabledPush $push
     *
     * @return void
     */
    public function handle(AccountDisabledPush $push): void
    {
        $push->send($this->fcmToken);
    }
}
