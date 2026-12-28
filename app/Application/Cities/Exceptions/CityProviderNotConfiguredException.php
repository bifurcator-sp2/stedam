<?php

declare(strict_types=1);

namespace App\Application\Cities\Exceptions;

use Throwable;

/**
 * Провайдер не зарегистрирован или у него нет обязательных настроек.
 */
final class CityProviderNotConfiguredException extends CityProviderException
{
    public function __construct(
        string $provider,
        string $message = 'Провайдер городов не настроен.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($provider, $message, $previous);
    }
}
