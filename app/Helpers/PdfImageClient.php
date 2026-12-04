<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mpdf\Http\ClientInterface;
use Mpdf\PsrHttpMessageShim\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Downloads the images of PDFs. mPDF's own client waits for an image as long as it takes, so a stalled one held a
 * patient's data export until the gateway dropped it.
 *
 * An image that fails or is out of time doesn't fail the PDF: mPDF shows a placeholder for it.
 */
class PdfImageClient implements ClientInterface
{
    /**
     * Seconds one image may take.
     */
    const TIME_LIMIT = 10;

    /**
     * Seconds all images of this client may take together. Only downloading counts, not the time PDFs take to render.
     */
    const TOTAL_TIME_LIMIT = 60;

    /**
     * @var int Milliseconds
     */
    private $timeSpent = 0;

    /**
     * @param \Psr\Http\Message\RequestInterface $request
     *
     * @return \Mpdf\PsrHttpMessageShim\Response
     */
    public function sendRequest(RequestInterface $request)
    {
        $url = (string) $request->getUri();
        $timeLeft = self::TOTAL_TIME_LIMIT * 1000 - $this->timeSpent;
        if ($timeLeft <= 0) {
            Log::warning('PDF: no time left to download image ' . $url);

            return new Response(504);
        }

        $start = now()->getTimestampMs();
        try {
            $response = Http::connectTimeout(5)
                ->timeout(min(self::TIME_LIMIT, $timeLeft / 1000))
                ->withoutRedirecting()
                ->get($url);

            return new Response($response->status(), [], $response->body());
        } catch (\Exception $e) {
            Log::warning('PDF: could not download image ' . $url . ': ' . $e->getMessage());

            return new Response(504);
        } finally {
            $this->timeSpent += now()->getTimestampMs() - $start;
        }
    }
}
