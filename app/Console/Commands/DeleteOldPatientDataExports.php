<?php

namespace App\Console\Commands;

use App\Models\PatientDataExport;
use Illuminate\Console\Command;

class DeleteOldPatientDataExports extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hi:clean-up-patient-data-exports';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete patient data exports older than ' . PatientDataExport::KEPT_FOR_HOURS . ' hours, with their files';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        PatientDataExport::where('created_at', '<=', now()->subHours(PatientDataExport::KEPT_FOR_HOURS))
            ->get()
            ->each(function (PatientDataExport $export) {
                $export->deleteFile();
                $export->delete();
            });

        return Command::SUCCESS;
    }
}
