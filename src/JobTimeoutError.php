<?php

/** Background work was still going when the wait ran out. $job is its job object as last read. */

declare(strict_types=1);

namespace MetricSensei;

class JobTimeoutError extends \RuntimeException
{
    /** @param array<string, mixed> $job */
    public function __construct(public readonly array $job)
    {
        parent::__construct('Job ' . ($job['id'] ?? '') . ' is still ' . ($job['status'] ?? 'running') . '.');
    }
}
