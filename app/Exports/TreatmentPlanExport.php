<?php

namespace App\Exports;

use App\Helpers\PdfHelper;
use App\Helpers\PdfImageClient;
use App\Helpers\TranslationHelper;
use App\Helpers\TreatmentActivityHelper;
use App\Models\Forwarder;
use App\Models\TreatmentPlan;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Mpdf\Output\Destination;

class TreatmentPlanExport
{
    /**
     * @var \App\Models\TreatmentPlan
     */
    private $treatmentPlan;

    /**
     * @var \Illuminate\Http\Request
     */
    private $request;

    /**
     * @var bool
     */
    private $isPatient;

    /**
     * @var \App\Helpers\PdfImageClient|null
     */
    private $imageClient;

    /**
     * TreatmentPlanExport constructor.
     *
     * @param \App\Models\TreatmentPlan $treatmentPlan
     * @param \Illuminate\Http\Request $request
     * @param bool $isPatient
     * @param \App\Helpers\PdfImageClient|null $imageClient See PdfHelper::create()
     */
    public function __construct(TreatmentPlan $treatmentPlan, Request $request, bool $isPatient = false, ?PdfImageClient $imageClient = null)
    {
        $this->treatmentPlan = $treatmentPlan;
        $this->request = $request;
        $this->isPatient = $isPatient;
        $this->imageClient = $imageClient;
    }

    /**
     * @return \Illuminate\Contracts\View\View
     */
    public function view(): View
    {
        $access_token = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);

        $diseaseName = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/disease/get-name/by-id', [
            'disease_id' => $this->treatmentPlan->disease_id,
        ])->throw()->body();

        $healthConditionGroupName = '';
        $healthConditionName = '';

        if ($this->treatmentPlan->health_condition_id) {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/health-condition/' .
                $this->treatmentPlan->health_condition_id);
            // One that was deleted (404) is left out: failing on it would make the plan impossible to export.
            $response->throwIf(!$response->notFound());

            if (isset($response->json()['data']['parent'])) {
                $healthConditionGroupName = $response->json()['data']['parent']['title'];
                $healthConditionName = $response->json()['data']['title'];
            }
        }

        $translations = TranslationHelper::getTranslations($this->request->input('lang'));
        $activityData = TreatmentActivityHelper::getActivities($this->treatmentPlan, $this->request, true, true);
        $activities = array_map(function ($activity) use ($translations) {
            $activity['title'] ??= $translations['activity.no_longer_available'] ?? 'No longer available';

            return $activity;
        }, $activityData['activities']);

        return view('exports.treatment_plan', [
            'diseaseName' => $diseaseName,
            'healthConditionGroupName' => $healthConditionGroupName,
            'healthConditionName' => $healthConditionName,
            'treatmentPlan' => $this->treatmentPlan,
            'activities' => $activities,
            'translations' => $translations,
            'isPatient' => $this->isPatient,
        ]);
    }

    /**
     * @param string $name
     * @param string $dest
     *
     * @return string
     * @throws \Mpdf\MpdfException
     */
    public function outPut($name = '', $dest = '')
    {
        $mpdf = PdfHelper::create(['orientation' => 'L'], $this->imageClient);
        $mpdf->setHeader('{PAGENO}');
        $mpdf->useSubstitutions = true;
        $mpdf->WriteHTML($this->view());
        return $mpdf->Output($name, $dest);
    }

    /**
     * Returns the PDF as a response, because letting mPDF echo it sends the headers before Laravel's response does.
     *
     * @return \Illuminate\Http\Response
     * @throws \Mpdf\MpdfException
     */
    public function inlineResponse()
    {
        return response($this->outPut('', Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="mpdf.pdf"',
        ]);
    }
}
