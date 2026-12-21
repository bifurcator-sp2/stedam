<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Trace;

/**
 * Трассировка одной попытки поиска размещения агрегата (только по
 * требованию, при объяснении слота). В обычном планировании не создаётся.
 */
final class SearchAttemptTrace
{
    /** @var list<array{date: string, weekday: string, reason: string}> */
    private array $skippedDates = [];

    /** @var list<array{date: string, weekday: string, start_local: string, end_local: string, effective_size: int, reason: string}> */
    private array $slotRejections = [];

    /** @var list<array{date: string, weekday: string, start_local: string, end_local: string, start: string, end: string, score: float|null, effective_size: int, selected: bool}> */
    private array $candidates = [];

    public function __construct(
        public readonly int $blockSize,
        public readonly string $kind,
        public readonly string $searchStartDate,
        public readonly string $horizonEnd,
        public readonly ?string $previousDate,
        public readonly string $notBefore,
        public readonly ?string $notAfter,
        public readonly bool $scoring,
    ) {}

    public function skipDate(string $date, string $weekday, string $reason): void
    {
        $this->skippedDates[] = [
            'date' => $date,
            'weekday' => $weekday,
            'reason' => $reason,
        ];
    }

    public function rejectSlot(
        string $date,
        string $weekday,
        string $startLocal,
        string $endLocal,
        int $effectiveSize,
        string $reason,
    ): void {
        $this->slotRejections[] = [
            'date' => $date,
            'weekday' => $weekday,
            'start_local' => $startLocal,
            'end_local' => $endLocal,
            'effective_size' => $effectiveSize,
            'reason' => $reason,
        ];
    }

    /**
     * @return int индекс добавленного кандидата
     */
    public function addCandidate(
        string $date,
        string $weekday,
        string $startLocal,
        string $endLocal,
        string $startIso,
        string $endIso,
        ?float $score,
        int $effectiveSize,
    ): int {
        $this->candidates[] = [
            'date' => $date,
            'weekday' => $weekday,
            'start_local' => $startLocal,
            'end_local' => $endLocal,
            'start' => $startIso,
            'end' => $endIso,
            'score' => $score,
            'effective_size' => $effectiveSize,
            'selected' => false,
        ];

        return array_key_last($this->candidates);
    }

    public function markSelected(int $candidateIndex): void
    {
        if (isset($this->candidates[$candidateIndex])) {
            $this->candidates[$candidateIndex]['selected'] = true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'block_size' => $this->blockSize,
            'search_start_date' => $this->searchStartDate,
            'horizon_end' => $this->horizonEnd,
            'previous_date' => $this->previousDate,
            'not_before' => $this->notBefore,
            'not_after' => $this->notAfter,
            'scoring' => $this->scoring,
            'skipped_dates' => $this->skippedDates,
            'slot_rejections' => $this->slotRejections,
            'candidates' => $this->candidates,
        ];
    }
}
