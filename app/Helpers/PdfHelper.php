<?php

namespace App\Helpers;

use Mpdf\Container\SimpleContainer;
use Mpdf\Mpdf;

/**
 * Class PdfHelper
 * @package App\Helpers
 */
class PdfHelper
{
    /**
     * The largest HTML, in bytes, a document can be written from.
     */
    const MAX_HTML_SIZE = 50000000;

    /**
     * Creates an mPDF document whose temporary files go to storage/app/mpdf.
     *
     * mPDF's default temp dir is vendor/mpdf/mpdf/tmp, which the PHP user often can't write to (vendor owned by
     * root after composer install), failing the patient data export with "mkdir(): Permission denied".
     * storage/ is writable by the app, and mPDF creates the folder when it's missing.
     *
     * mPDF also refuses HTML larger than pcre.backtrack_limit, 1 MB by default: a chat of some 3000 messages or a plan
     * of half a year was over it, failing the export. The limit is raised for the rest of the request only.
     *
     * @param array $config
     * @param \App\Helpers\PdfImageClient|null $imageClient Pass the same one to PDFs made in one request, so they share
     *                                                        its time limit.
     * @return \Mpdf\Mpdf
     */
    public static function create(array $config = [], ?PdfImageClient $imageClient = null)
    {
        if ((int) ini_get('pcre.backtrack_limit') < self::MAX_HTML_SIZE) {
            ini_set('pcre.backtrack_limit', (string) self::MAX_HTML_SIZE);
        }

        return new Mpdf(
            array_merge(['tempDir' => storage_path('app/mpdf')], $config),
            new SimpleContainer(['httpClient' => $imageClient ?? new PdfImageClient()])
        );
    }
}
