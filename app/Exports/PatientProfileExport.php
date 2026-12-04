<?php

namespace App\Exports;

use App\Helpers\PdfHelper;
use App\Helpers\TranslationHelper;
use App\Models\Forwarder;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Http;

class PatientProfileExport
{
    /**
     * Seconds each name lookup may take.
     */
    const LOOKUP_TIME_LIMIT = 10;

    /**
     * @var \App\Models\User
     */
    private $user;

    /**
     * ProfileExport constructor.
     *
     * @param \App\Models\User $user
     */
    public function __construct(User $user)
    {
        $this->user = $user;
    }

    /**
     * The export fails when a name can't be looked up, rather than leaving it out unnoticed. What was deleted has no name
     * anymore and is left out.
     *
     * @return \Illuminate\Contracts\View\View
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function view(): View
    {
        $user = $this->user;
        $translations = TranslationHelper::getTranslations($user->language_id);
        $careTeam = $this->careTeamNames();

        return view('exports.patient_profile', [
            'user' => $user,
            'translations' => $translations,
            'language' => $user->language_id ? $this->fromAdminService('/language/by-id/' . $user->language_id, [], 'data.name') : '',
            'clinic' => $user->clinic_id ? $this->fromAdminService('/internal/clinic/by-ids', ['ids' => [$user->clinic_id]], 'data.0.name') : '',
            'phcService' => $user->phc_service_id
                ? $this->fromAdminService('/internal/phc-service/by-ids', ['ids' => [$user->phc_service_id]], 'data.0.name')
                : '',
            'therapists' => $this->namesWithLead($careTeam, $user->therapist_id, $user->secondary_therapists, $translations),
            'phcWorkers' => $this->namesWithLead($careTeam, $user->phc_worker_id, $user->supplementary_phc_workers, $translations),
        ]);
    }

    /**
     * @param string $path
     * @param array $query
     * @param string $key Where the value is in the response.
     *
     * @return string|null
     * @throws \Illuminate\Http\Client\RequestException
     */
    private function fromAdminService($path, $query, $key)
    {
        return Http::withToken(Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE))
            ->timeout(self::LOOKUP_TIME_LIMIT)
            ->get(env('ADMIN_SERVICE_URL') . $path, $query)
            ->throw()
            ->json($key);
    }

    /**
     * The names of the patient's therapists and healthcare workers: the therapist service has both, as one kind of user.
     *
     * @return array By id
     * @throws \Illuminate\Http\Client\RequestException
     */
    private function careTeamNames()
    {
        $ids = collect([
            $this->user->therapist_id,
            ...($this->user->secondary_therapists ?? []),
            $this->user->phc_worker_id,
            ...($this->user->supplementary_phc_workers ?? []),
        ])->filter()->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $users = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->timeout(self::LOOKUP_TIME_LIMIT)
            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-ids', [
                'ids' => $ids->toJson(),
                // Names are only returned to certain user types.
                'user_type' => User::GROUP_THERAPIST,
            ])
            ->throw()
            ->json('data');

        return collect($users)->mapWithKeys(fn ($user) => [$user['id'] => $user['last_name'] . ' ' . $user['first_name']])->all();
    }

    /**
     * @param array $names By id
     * @param int|null $leadId
     * @param array|null $otherIds
     * @param array $translations
     *
     * @return string
     */
    private function namesWithLead($names, $leadId, $otherIds, $translations)
    {
        $lead = $names[$leadId ?? ''] ?? null;

        return collect($otherIds)
            ->reject(fn ($id) => $id == $leadId)
            ->map(fn ($id) => $names[$id] ?? null)
            ->prepend($lead ? $lead . ' (' . ($translations['phc.patient.therapist_type.lead'] ?? 'Lead') . ')' : null)
            ->filter()
            ->implode(', ');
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
        $mpdf = PdfHelper::create();
        $mpdf->WriteHTML($this->view());
        return $mpdf->Output($name, $dest);
    }
}
