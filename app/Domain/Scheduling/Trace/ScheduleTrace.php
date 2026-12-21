<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Trace;

/**
 * Трассировка планирования одного плана. Создаётся только для запроса
 * объяснения слота; основной расчёт её не собирает.
 */
final class ScheduleTrace
{
    /** @var list<BlockSearchTrace> */
    private array $blocks = [];

    /** @var list<array{lesson_number: int, start_local: string, end_local: string, start: string, end: string}> */
    private array $manualStarts = [];

    private bool $hasWeeklyRhythm = false;

    public function addBlock(BlockSearchTrace $block): void
    {
        $this->blocks[] = $block;
    }

    public function setHasWeeklyRhythm(bool $hasWeeklyRhythm): void
    {
        $this->hasWeeklyRhythm = $hasWeeklyRhythm;
    }

    public function hasWeeklyRhythm(): bool
    {
        return $this->hasWeeklyRhythm;
    }

    public function addManualStart(
        int $lessonNumber,
        string $startLocal,
        string $endLocal,
        string $startIso,
        string $endIso,
    ): void {
        $this->manualStarts[] = [
            'lesson_number' => $lessonNumber,
            'start_local' => $startLocal,
            'end_local' => $endLocal,
            'start' => $startIso,
            'end' => $endIso,
        ];
    }

    /**
     * @return list<BlockSearchTrace>
     */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * @return list<array{lesson_number: int, start_local: string, end_local: string, start: string, end: string}>
     */
    public function manualStarts(): array
    {
        return $this->manualStarts;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'manual_starts' => $this->manualStarts,
            'blocks' => array_map(
                static fn (BlockSearchTrace $block): array => $block->toArray(),
                $this->blocks,
            ),
        ];
    }
}
