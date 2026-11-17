<?php

declare(strict_types=1);

namespace App\Service\Carrier;

/**
 * The carrier could not be reached or answered with something that is not
 * tracking data (transport error, timeout, a non-JSON body).
 */
final class CarrierException extends \RuntimeException
{
}
