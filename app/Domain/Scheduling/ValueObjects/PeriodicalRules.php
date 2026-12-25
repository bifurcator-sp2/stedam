<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Настройки периодичности расписания домена
 * (learn_domains.rules.periodical, docs/scheduler.md §2.4.2).
 *
 * Периодичный режим: один цикл расписания строится по остальным правилам
 * домена, затем шаблон повторяется на нужное число циклов; ручные постановки
 * уроков в plane_schedules.rules в таком домене запрещены (для правок штампа
 * используется learn_domains.rules.cycleOverrides).
 * Значения по умолчанию: enabled = true, period = week, periodLength = 1.
 */
final readonly class PeriodicalRules
{
    public function __construct(
        public bool $enabled = true,
        public PeriodicityPeriod $period = PeriodicityPeriod::Week,
        public int $periodLength = 1,
    ) {
        if ($periodLength < 1) {
            throw new InvalidScheduleConstraint('periodical.periodLength must be a positive integer');
        }
    }

    public static function default(): self
    {
        return new self();
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['enabled', 'period', 'periodLength']);

        $enabled = $data['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new InvalidScheduleConstraint('periodical.enabled must be a boolean');
        }

        $periodValue = $data['period'] ?? PeriodicityPeriod::Week->value;
        if (!is_string($periodValue)) {
            throw new InvalidScheduleConstraint('periodical.period must be a string');
        }

        $period = PeriodicityPeriod::tryFrom($periodValue)
            ?? throw new InvalidScheduleConstraint(
                "Unknown periodical.period: {$periodValue}"
            );

        $periodLength = $data['periodLength'] ?? 1;
        if (!is_int($periodLength)) {
            throw new InvalidScheduleConstraint('periodical.periodLength must be an integer');
        }

        return new self($enabled, $period, $periodLength);
    }

    /**
     * @return array{enabled: bool, period: string, periodLength: int}
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'period' => $this->period->value,
            'periodLength' => $this->periodLength,
        ];
    }
}
