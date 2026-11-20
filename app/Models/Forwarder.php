<?php

namespace App\Models;

use App\Helpers\KeycloakHelper;
use Illuminate\Database\Eloquent\Model;

class Forwarder extends Model
{
    const GADMIN_SERVICE = 'global_admin';
    const ADMIN_SERVICE = 'admin';
    const THERAPIST_SERVICE = 'therapist';
    const PATIENT_SERVICE = 'patient';

    /**
     * @param string $service_name
     * @param string|null $country Of the patient service: the VN one is a deployment of its own.
     *
     * @return mixed
     */
    public static function getAccessToken($service_name, $country = null)
    {
        if ($service_name === self::GADMIN_SERVICE) {
            return KeycloakHelper::getGAdminKeycloakAccessToken();
        }

        if ($service_name === self::ADMIN_SERVICE) {
            return KeycloakHelper::getAdminKeycloakAccessToken();
        }

        if ($service_name === self::THERAPIST_SERVICE) {
            return KeycloakHelper::getTherapistKeycloakAccessToken();
        }

        if ($service_name === self::PATIENT_SERVICE) {
            return KeycloakHelper::getPatientAccessToken($country);
        }
    }
}
