<?php

/** Background work ended with the status "failed". $job is its job object. */

declare(strict_types=1);

namespace MetricSensei;

class JobFailedError extends \RuntimeException
{
    /** @param array<string, mixed> $job */
    public function __construct(public readonly array $job)
    {
        parent::__construct('Job ' . ($job['id'] ?? '') . ' failed.');
    }
}
