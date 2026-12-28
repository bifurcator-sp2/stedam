<?php

declare(strict_types=1);

namespace App\Application\Cities\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Провайдер городов недоступен или вернул ошибку.
 */
class CityProviderException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
