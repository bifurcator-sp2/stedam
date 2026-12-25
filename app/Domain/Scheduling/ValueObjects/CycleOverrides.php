<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Упорядоченный список ручных правок штампа цикла
 * (learn_domains.rules.cycleOverrides).
 *
 * Правки применяются последовательно к автоматическому штампу каждого плана.
 * Порядок важен: add/remove меняют нумерацию слотов, а последующие move/
 * remove/add адресуются уже к изменившемуся штампу.
 */
final readonly class CycleOverrides
{
    /**
     * @param  list<CycleOverride>  $overrides
     */
    private function __construct(private array $overrides) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public static function fromArray(mixed $data): self
    {
        if (! is_array($data)) {
            throw new InvalidScheduleConstraint('cycleOverrides must be an array');
        }
        if (! array_is_list($data)) {
            throw new InvalidScheduleConstraint('cycleOverrides must be a list');
        }

        $overrides = [];
        foreach ($data as $entry) {
            $overrides[] = CycleOverride::fromArray($entry);
        }

        return new self($overrides);
    }

    public function isEmpty(): bool
    {
        return $this->overrides === [];
    }

    public function count(): int
    {
        return count($this->overrides);
    }

    /**
     * @return list<CycleOverride>
     */
    public function all(): array
    {
        return $this->overrides;
    }

    /**
     * @return list<CycleOverride>
     */
    public function forPlan(int $planeScheduleId): array
    {
        return array_values(array_filter(
            $this->overrides,
            static fn (CycleOverride $override): bool => $override->planeScheduleId === $planeScheduleId,
        ));
    }

    public function with(CycleOverride ...$added): self
    {
        return new self(array_merge($this->overrides, $added));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (CycleOverride $override): array => $override->toArray(),
            $this->overrides,
        );
    }
}
