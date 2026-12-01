<?php

/** A request that got no answer at all (no network, DNS, a timeout), thrown by a Transport. */

declare(strict_types=1);

namespace MetricSensei;

class TransportException extends \RuntimeException
{
}
