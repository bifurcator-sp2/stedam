<?php

declare(strict_types=1);

namespace App\Application\AI\Exceptions;

use RuntimeException;
use Throwable;

class LlmRequestException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $responseBody = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
