<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Trace;

/**
 * Трассировка поиска одного агрегата: какие уроки запрашивались, какие
 * размещены и какие попытки поиска выполнялись.
 */
final class BlockSearchTrace
{
    /** @var list<SearchAttemptTrace> */
    private array $attempts = [];

    /** @var list<int> */
    private array $placedLessonNumbers = [];

    /**
     * @param list<int> $requestedLessonNumbers
     */
    public function __construct(
        public readonly array $requestedLessonNumbers,
        public readonly int $requestedSize,
    ) {}

    public function addAttempt(SearchAttemptTrace $attempt): void
    {
        $this->attempts[] = $attempt;
    }

    /**
     * @param list<int> $lessonNumbers
     */
    public function setPlacedLessonNumbers(array $lessonNumbers): void
    {
        $this->placedLessonNumbers = $lessonNumbers;
    }

    /**
     * @return list<int>
     */
    public function placedLessonNumbers(): array
    {
        return $this->placedLessonNumbers;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'requested_lessons' => $this->requestedLessonNumbers,
            'requested_size' => $this->requestedSize,
            'placed_lessons' => $this->placedLessonNumbers,
            'attempts' => array_map(
                static fn (SearchAttemptTrace $attempt): array => $attempt->toArray(),
                $this->attempts,
            ),
        ];
    }
}
