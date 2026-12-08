<?php

namespace App\Ai;

use RuntimeException;
use Throwable;

/**
 * An AI provider could not answer this call (refused, rate-limited, down, no key).
 * Nothing was charged. $downSeconds: how long to skip this provider (0 = don't skip).
 */
class ProviderUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly int $downSeconds = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
