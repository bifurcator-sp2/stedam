<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Набор ручных правок штампа виртуальных планов песочницы.
 *
 * Правки сгруппированы по plan_key. Записи для планов, отсутствующих в
 * текущем запросе, просто не применяются — как устаревшие cycleOverrides
 * реальных планов.
 */
final readonly class SandboxCycleOverrides
{
    /**
     * @param  array<string, list<SandboxCycleOverride>>  $byPlan
     */
    private function __construct(private array $byPlan) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public static function fromArray(mixed $data): self
    {
        if (! is_array($data)) {
            throw new InvalidScheduleConstraint('virtual_cycle_overrides must be an array');
        }
        if (! array_is_list($data)) {
            throw new InvalidScheduleConstraint('virtual_cycle_overrides must be a list');
        }

        /** @var array<string, list<SandboxCycleOverride>> $byPlan */
        $byPlan = [];
        foreach ($data as $entry) {
            $override = SandboxCycleOverride::fromArray($entry);
            $byPlan[$override->planKey][] = $override;
        }

        return new self($byPlan);
    }

    public function isEmpty(): bool
    {
        return $this->byPlan === [];
    }

    /**
     * @return list<SandboxCycleOverride>
     */
    public function forPlan(string $planKey): array
    {
        return $this->byPlan[$planKey] ?? [];
    }

    /**
     * @return array<string, list<SandboxCycleOverride>>
     */
    public function byPlanKey(): array
    {
        return $this->byPlan;
    }
}
