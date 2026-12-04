<?php

namespace App\Exports;

use App\Helpers\PdfHelper;
use App\Helpers\TranslationHelper;
use Illuminate\Contracts\View\View;

class ChatExport
{
    /**
     * @var array $messages
     */
    private $messages;

    /**
     * @var array $patient
     */
    private $patient;

    /**
     * @var array $therapist
     */
    private $therapist;

    /**
     * @var string $timezone
     */
    private $timezone;

    /**
     * @var int|null $languageId
     */
    private $languageId;

    /**
     * ProfileExport constructor.
     *
     * @param array $messages
     * @param array $patient
     * @param array $therapist
     * @param string $timezone
     * @param int|null $languageId Used when no one is signed in.
     *
     */
    public function __construct($messages, $patient, $therapist, $timezone, $languageId = null)
    {
        $this->messages = $messages;
        $this->patient = $patient;
        $this->therapist = $therapist;
        $this->timezone = $timezone;
        $this->languageId = $languageId;
    }

    /**
     * @return \Illuminate\Contracts\View\View
     */
    public function view(): View
    {
        return view('exports.chat', [
            'messages' => $this->messages,
            'patient' => $this->patient,
            'therapist' => $this->therapist,
            'timezone' => $this->timezone,
            'translations' => TranslationHelper::getTranslations($this->languageId),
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
        $mpdf = PdfHelper::create();
        $mpdf->WriteHTML($this->view());
        return $mpdf->Output($name, $dest);
    }
}
