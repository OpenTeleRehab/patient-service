<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The other service could not tell whether an appointment overlaps, so the appointment is refused rather than risk a
 * double booking.
 */
class AppointmentOverlapCheckException extends RuntimeException
{
    /**
     * Refused like an overlap, in the envelope the web app and the mobile app read.
     *
     * @return array
     */
    public function render(): array
    {
        return ['success' => false, 'message' => 'error_message.appointment_overlap_check_failed'];
    }
}
