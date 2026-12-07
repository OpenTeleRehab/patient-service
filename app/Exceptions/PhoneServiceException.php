<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A patient phone number could not be checked or kept in step with another service.
 */
class PhoneServiceException extends RuntimeException
{
}
