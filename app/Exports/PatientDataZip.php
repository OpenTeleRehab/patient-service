<?php

namespace App\Exports;

use App\Helpers\PatientExportHelper;
use App\Helpers\PdfImageClient;
use App\Models\User;
use Illuminate\Http\Request;
use Mpdf\Output\Destination;

/**
 * Everything a patient can download about themselves: their profile, treatment plans and chats.
 */
class PatientDataZip
{
    /**
     * @var \App\Models\User
     */
    private $user;

    /**
     * @var string
     */
    private $timezone;

    /**
     * @var int
     */
    private $chatTimeLimit;

    /**
     * @param \App\Models\User $user
     * @param string $timezone One PatientExportHelper::timezone() returned.
     * @param int $chatTimeLimit See PatientChatsExport
     */
    public function __construct(User $user, $timezone, $chatTimeLimit = PatientChatsExport::TIME_LIMIT)
    {
        $this->user = $user;
        $this->timezone = $timezone;
        $this->chatTimeLimit = $chatTimeLimit;
    }

    /**
     * @param \App\Models\User $user
     *
     * @return string Without the extension
     */
    public static function name(User $user)
    {
        return PatientExportHelper::zipName($user->last_name . '_' . $user->first_name) ?: $user->identity;
    }

    /**
     * Leaves no file behind when it fails.
     *
     * @param string $path Overwritten when it exists.
     *
     * @return void
     * @throws \Throwable
     */
    public function writeTo($path)
    {
        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($path);

            throw new \RuntimeException('Patient export: could not create the zip file for user ' . $this->user->id);
        }

        // Put everything in one root folder so extracting doesn't spill files into the current directory.
        $root = self::name($this->user) . '/';
        $chatsExport = new PatientChatsExport($this->user, $this->timezone, $this->chatTimeLimit);
        $isZipOpen = true;

        try {
            $patientProfileExport = new PatientProfileExport($this->user);
            $zip->addFromString($root . 'profile.pdf', $patientProfileExport->Output('profile.pdf', Destination::STRING_RETURN));

            // The treatment plans' exercises, materials and questionnaires are fetched in this language.
            $request = new Request(['lang' => $this->user->language_id]);
            $imageClient = new PdfImageClient();
            foreach ($this->user->treatmentPlans()->get() as $treatmentPlan) {
                $treatmentPlanExport = new TreatmentPlanExport($treatmentPlan, $request, true, $imageClient);
                $zip->addFromString(
                    $root . PatientExportHelper::zipName($treatmentPlan->name . '_' . $treatmentPlan->start_date->format('Y-m-d')) . '.pdf',
                    $treatmentPlanExport->Output('treatment_plan.pdf', Destination::STRING_RETURN)
                );
            }

            $chatsExport->addTo($zip, $root);

            // A failed close() leaves the archive unusable (any further call throws ValueError), so it counts as closed
            // either way. Its warning is silenced, as Laravel would turn it into an exception without the reason.
            $isZipOpen = false;
            if (!@$zip->close()) {
                throw new \RuntimeException('Patient export: could not write the zip file: ' . (error_get_last()['message'] ?? 'unknown error'));
            }
        } catch (\Throwable $e) {
            // Drop what was added, so the archive isn't written out when it's freed, then remove the file.
            if ($isZipOpen) {
                try {
                    $zip->unchangeAll();
                    @$zip->close();
                } catch (\Throwable) {
                    // The original error is the one to report.
                }
            }
            @unlink($path);

            throw $e;
        } finally {
            $chatsExport->deleteTemporaryFiles();
        }
    }
}
