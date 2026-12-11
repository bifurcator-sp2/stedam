<?php

declare(strict_types=1);

namespace App\Domain\Health;

/**
 * Контракт одной health-проверки.
 *
 * Реализация не должна бросать исключения «наружу»: если проверка упала,
 * HealthChecker сам превратит это в critical с текстом ошибки. Но если
 * проверка может вернуть осмысленный warning/critical — лучше вернуть
 * HealthCheckResult с сообщением и контекстом.
 */
interface HealthCheck
{
    public function run(): HealthCheckResult;
}
