<?php

namespace App\Http\Controllers;

use App\Enums\ExportStatus;
use App\Exports\PatientDataZip;
use App\Helpers\PatientExportHelper;
use App\Jobs\GeneratePatientDataExport;
use App\Models\PatientDataExport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * "Download my data": the app starts an export, asks for its status until it's ready, then downloads the zip.
 */
class PatientDataExportController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function store(Request $request)
    {
        $userId = Auth::id();
        $timezone = PatientExportHelper::timezone($request->input('timezone'));

        $export = DB::transaction(function () use ($userId, $timezone) {
            // One request at a time per patient, so a double tap doesn't start two exports.
            User::whereKey($userId)->lockForUpdate()->first();

            $export = PatientDataExport::where('user_id', $userId)->reusable()->latest()->first();
            if ($export && ($export->status === ExportStatus::IN_PROGRESS || $export->isReady())) {
                return $export;
            }

            $export = PatientDataExport::create([
                'user_id' => $userId,
                'status' => ExportStatus::IN_PROGRESS,
                'timezone' => $timezone,
            ]);
            // In the transaction: the job is in the same database, so there's never an export without its job.
            GeneratePatientDataExport::dispatch($export);

            return $export;
        });

        return $this->statusResponse($export);
    }

    /**
     * @param string $id
     *
     * @return array
     */
    public function show($id)
    {
        return $this->statusResponse($this->ownExport($id));
    }

    /**
     * The zip stays until it's cleaned up, so a download that was cut off can be repeated.
     *
     * @param string $id
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function download($id)
    {
        $export = $this->ownExport($id);
        abort_unless($export->isReady(), 404);

        $export->update(['downloaded_at' => now()]);

        return response()->download($export->path(), PatientDataZip::name(Auth::user()) . '.zip');
    }

    /**
     * @param string $id
     *
     * @return \App\Models\PatientDataExport
     */
    private function ownExport($id)
    {
        return PatientDataExport::where('user_id', Auth::id())->findOrFail($id);
    }

    /**
     * @param \App\Models\PatientDataExport $export
     *
     * @return array
     */
    private function statusResponse(PatientDataExport $export)
    {
        return ['success' => true, 'data' => ['id' => $export->id, 'status' => $export->status->value]];
    }
}
