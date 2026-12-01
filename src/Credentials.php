<?php

/**
 * How a client signs in: a BearerAuth (a fixed token, or a function giving a fresh one) or KeyCredentials (a key
 * ID and its secret). Neither ever shows a secret or a token when printed or dumped.
 */

declare(strict_types=1);

namespace MetricSensei;

interface Credentials
{
    /** A description that never shows a secret or a token. */
    public function __toString(): string;
}
