<?php

namespace App\Helpers;

use Mpdf\Mpdf;

/**
 * Class PdfHelper
 * @package App\Helpers
 */
class PdfHelper
{
    /**
     * Creates an mPDF document whose temporary files go to storage/app/mpdf.
     *
     * mPDF's default temp dir is vendor/mpdf/mpdf/tmp, which the PHP user often can't write to (vendor owned by
     * root after composer install), failing the patient data export with "mkdir(): Permission denied".
     * storage/ is writable by the app, and mPDF creates the folder when it's missing.
     *
     * @param array $config
     * @return \Mpdf\Mpdf
     */
    public static function create(array $config = [])
    {
        return new Mpdf(array_merge(['tempDir' => storage_path('app/mpdf')], $config));
    }
}
