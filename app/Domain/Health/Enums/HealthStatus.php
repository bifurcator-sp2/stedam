<?php

declare(strict_types=1);

namespace App\Domain\Health\Enums;

/**
 * Статус health-проверки.
 *
 * Числовые коды стабильны и используются в Grafana/Prometheus:
 *   0 — unknown, 1 — ok, 2 — warning, 3 — critical.
 */
enum HealthStatus: string
{
    case Unknown = 'unknown';
    case Ok = 'ok';
    case Warning = 'warning';
    case Critical = 'critical';

    public function code(): int
    {
        return match ($this) {
            self::Unknown => 0,
            self::Ok => 1,
            self::Warning => 2,
            self::Critical => 3,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'Неизвестно',
            self::Ok => 'Норма',
            self::Warning => 'Деградация',
            self::Critical => 'Критично',
        };
    }

    public function isProblem(): bool
    {
        return $this === self::Warning || $this === self::Critical;
    }

    public static function fromCode(int $code): self
    {
        return match ($code) {
            1 => self::Ok,
            2 => self::Warning,
            3 => self::Critical,
            default => self::Unknown,
        };
    }
}
