<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\Trace\ScheduleTrace;

/**
 * Трассы расчёта расписания по требованию: отдельно для реальных планов
 * и виртуальных планов песочницы. Обычный расчёт её не создаёт.
 */
final class ScheduleTraceCollection
{
    /** @var array<int, ScheduleTrace> */
    private array $background = [];

    /** @var array<string, ScheduleTrace> */
    private array $sandbox = [];

    public function addBackground(int $planId, ScheduleTrace $trace): void
    {
        $this->background[$planId] = $trace;
    }

    public function addSandbox(string $planKey, ScheduleTrace $trace): void
    {
        $this->sandbox[$planKey] = $trace;
    }

    public function background(int $planId): ?ScheduleTrace
    {
        return $this->background[$planId] ?? null;
    }

    public function sandbox(string $planKey): ?ScheduleTrace
    {
        return $this->sandbox[$planKey] ?? null;
    }
}
