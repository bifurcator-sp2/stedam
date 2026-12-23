<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Параметры одного урока в расписании домена: длительность и перерыв после.
 */
final readonly class LessonPeriod
{
    public const DEFAULT_DURATION = 40;
    public const DEFAULT_BREAK = 5;

    public function __construct(
        public int $duration = self::DEFAULT_DURATION,
        public int $breakAfter = self::DEFAULT_BREAK,
    ) {
        if ($duration < 1) {
            throw new InvalidScheduleConstraint('lesson duration must be a positive integer');
        }
        if ($breakAfter < 0) {
            throw new InvalidScheduleConstraint('lesson break must be a non-negative integer');
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['duration', 'break', 'break_after']);

        $duration = $data['duration'] ?? self::DEFAULT_DURATION;
        if (!is_int($duration) || $duration < 1) {
            throw new InvalidScheduleConstraint('lesson duration must be a positive integer');
        }

        $break = $data['break'] ?? $data['break_after'] ?? self::DEFAULT_BREAK;
        if (!is_int($break) || $break < 0) {
            throw new InvalidScheduleConstraint('lesson break must be a non-negative integer');
        }

        return new self($duration, $break);
    }

    /**
     * @return array{duration: int, break: int}
     */
    public function toArray(): array
    {
        return [
            'duration' => $this->duration,
            'break' => $this->breakAfter,
        ];
    }
}
