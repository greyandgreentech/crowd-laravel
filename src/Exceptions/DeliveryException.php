<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Exceptions;

use RuntimeException;

final class DeliveryException extends RuntimeException
{
    public function __construct(
        public readonly bool $retryable,
        public readonly int $retryAfter = 0,
        public readonly ?int $status = null,
    ) {
        parent::__construct($retryable ? 'Temporary Crowd delivery failure.' : 'Permanent Crowd delivery failure.');
    }
}
