<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessUserDeletion implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    protected string $entityName;
    protected int $entityId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $entityName, int $entityId)
    {
        $this->entityName = $entityName;
        $this->entityId = $entityId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $entityColumnMap = [
            'country' => 'country_id',
            'region' => 'region_id',
            'province' => 'province_id',
            'rehab_service' => 'clinic_id',
            'phc_service' => 'phc_service_id',
        ];

        $column = $entityColumnMap[$this->entityName];

        $deletedRows = 0;

        // Include soft-deleted patients: they are still listed in the admin portal
        $query = User::withTrashed()->where($column, $this->entityId);

        // Get only rehab service patients excluding the referral patients
        if ($this->entityName === 'rehab_service') {
            $query->whereNull('phc_worker_id')->whereNull('phc_service_id');
        }
        $query->get()
            ->each(function ($user) use (&$deletedRows) {
                $user->forceDelete();
                $deletedRows++;
            });

        if ($deletedRows > 0) {
            Log::info('Successfully deleted ' . $deletedRows . ' patients belonging to ' . $this->entityName . ' id ' . $this->entityId);
        } else {
            Log::info('No patients found to delete for ' . $this->entityName . ' id ' . $this->entityId);
        }
    }
}
