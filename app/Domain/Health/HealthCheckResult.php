<?php

declare(strict_types=1);

namespace App\Domain\Health;

use App\Domain\Health\Enums\HealthStatus;

/**
 * Результат одного прогона health-проверки.
 *
 * Это «сырой» статус: HealthChecker применяет пороги и решает, менять ли
 * эффективный статус и эмитить ли событие.
 */
final readonly class HealthCheckResult
{
    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $labels
     */
    public function __construct(
        public HealthStatus $status,
        public string $message = '',
        public array $context = [],
        public array $labels = [],
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $labels
     */
    public static function ok(string $message = '', array $context = [], array $labels = []): self
    {
        return new self(HealthStatus::Ok, $message, $context, $labels);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $labels
     */
    public static function warning(string $message, array $context = [], array $labels = []): self
    {
        return new self(HealthStatus::Warning, $message, $context, $labels);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $labels
     */
    public static function critical(string $message, array $context = [], array $labels = []): self
    {
        return new self(HealthStatus::Critical, $message, $context, $labels);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $labels
     */
    public static function unknown(string $message = '', array $context = [], array $labels = []): self
    {
        return new self(HealthStatus::Unknown, $message, $context, $labels);
    }
}
