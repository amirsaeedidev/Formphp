<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

final class RateLimitException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter)
    {
        parent::__construct($message);
    }
}
