<?php

declare(strict_types=1);

namespace App\Events;

use App\Domain\Health\Enums\HealthStatus;
use Carbon\CarbonImmutable;

/**
 * Эффективный статус проверки изменился.
 *
 * Слушатель решает, отправлять ли уведомление: initial unknown→ok и
 * recovery-сценарии обрабатываются в HealthStatusChanged::shouldNotify().
 */
final readonly class HealthStatusChanged
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $checkKey,
        public string $component,
        public HealthStatus $from,
        public HealthStatus $to,
        public string $message,
        public array $context,
        public CarbonImmutable $occurredAt,
    ) {}

    public function shouldNotify(): bool
    {
        if ($this->from === $this->to) {
            return false;
        }

        // Первый успешный прогон не должен будить админов.
        if ($this->from === HealthStatus::Unknown && $this->to === HealthStatus::Ok) {
            return false;
        }

        // Потеря данных (unknown) — это не деградация сервиса; не спамим.
        if ($this->to === HealthStatus::Unknown) {
            return false;
        }

        return true;
    }

    public function isRecovery(): bool
    {
        return $this->from->isProblem() && $this->to === HealthStatus::Ok;
    }
}
