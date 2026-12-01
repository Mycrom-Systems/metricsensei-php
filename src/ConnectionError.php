<?php

/** The API could not be reached (no network, DNS, a timeout), after the retries. */

declare(strict_types=1);

namespace MetricSensei;

class ConnectionError extends \RuntimeException
{
}
