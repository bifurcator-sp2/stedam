<?php

declare(strict_types=1);

namespace App\Domain\Health;

/**
 * Полное описание проверки: чем проверять, как часто, какие пороги.
 */
final readonly class HealthCheckDefinition
{
    public function __construct(
        public string $key,
        public string $component,
        public HealthCheck $check,
        public int $interval,
        public int $failureThreshold,
        public int $recoveryThreshold,
        public int $cooldown,
    ) {}
}
