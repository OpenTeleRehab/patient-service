<?php

namespace App\Helpers;

use Illuminate\Http\Request;

/**
 * The patient service is deployed twice, the global one and the VN one. Krakend sends a request to the VN one by its
 * `country` header.
 */
class PatientServiceHelper
{
    /**
     * @return string|null The upper case ISO code, null where there is no VN patient service.
     */
    public static function vnCountry(): ?string
    {
        return strtoupper((string) config('settings.vn_country_iso')) ?: null;
    }

    /**
     * @param string|null $country
     *
     * @return bool
     */
    public static function isVn(?string $country): bool
    {
        $vnCountry = self::vnCountry();

        return $vnCountry !== null && strtoupper((string) $country) === $vnCountry;
    }

    /**
     * Without a VN country there is no other patient service: a request to it would come back to this one.
     *
     * @return bool
     */
    public static function hasOther(): bool
    {
        return env('PATIENT_SERVICE_URL') && self::vnCountry() !== null;
    }

    /**
     * The country of the patient service that did not get this request. Only when there is one, see hasOther().
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return string|null Null for the global one.
     */
    public static function otherCountry(Request $request): ?string
    {
        return self::isVn($request->header('country')) ? null : self::vnCountry();
    }
}
