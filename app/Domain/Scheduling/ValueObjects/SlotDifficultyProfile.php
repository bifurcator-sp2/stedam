<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Профиль сложности слотов домена: жёсткий потолок и целевой вес.
 *
 * Ключ — день недели и 1-based номер урока в дневной сетке домена. Значение
 * max = 0 запрещает слот; положительное значение — максимально допустимый
 * вес урока. Если записи нет, слот не ограничен. preferred — целевой вес
 * урока в слоте (мягкая оценка планировщика).
 *
 * Профиль применяется к каждому циклу периодического расписания (неделя
 * цикла не является частью ключа): номер урока считается по фактической
 * сетке дня для соответствующей недели цикла.
 */
final readonly class SlotDifficultyProfile
{
    public const int MAX_LESSON_NUMBER = 48;

    /**
     * @param array<string, array<int, float>> $max
     * @param array<string, array<int, float>> $preferred
     */
    private function __construct(
        private array $max,
        private array $preferred,
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['max', 'preferred']);

        $max = self::parseMatrix($data['max'] ?? [], 'max');
        $preferred = self::parseMatrix($data['preferred'] ?? [], 'preferred');

        foreach ($preferred as $weekday => $entries) {
            foreach ($entries as $lessonNumber => $target) {
                $limit = $max[$weekday][$lessonNumber] ?? null;
                if ($limit === null) {
                    continue;
                }
                if ($limit <= 0.0 && $target > 0.0) {
                    throw new InvalidScheduleConstraint(
                        "Preferred weight for {$weekday} lesson {$lessonNumber} must be 0 for a forbidden slot"
                    );
                }
                if ($limit > 0.0 && $target > $limit) {
                    throw new InvalidScheduleConstraint(
                        "Preferred weight for {$weekday} lesson {$lessonNumber} must not exceed max"
                    );
                }
            }
        }

        return new self($max, $preferred);
    }

    public function isEmpty(): bool
    {
        return $this->max === [] && $this->preferred === [];
    }

    public function hasPreferred(): bool
    {
        return $this->preferred !== [];
    }

    public function maxWeight(Weekday $weekday, int $lessonNumber): ?float
    {
        return $this->max[$weekday->value][$lessonNumber] ?? null;
    }

    public function preferredWeight(Weekday $weekday, int $lessonNumber): ?float
    {
        return $this->preferred[$weekday->value][$lessonNumber] ?? null;
    }

    public function isForbidden(Weekday $weekday, int $lessonNumber): bool
    {
        $max = $this->maxWeight($weekday, $lessonNumber);

        return $max !== null && $max <= 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [];

        if ($this->max !== []) {
            $result['max'] = $this->normalizeForOutput($this->max);
        }
        if ($this->preferred !== []) {
            $result['preferred'] = $this->normalizeForOutput($this->preferred);
        }

        return $result;
    }

    /**
     * @return array<string, array<int, float>>
     */
    private static function parseMatrix(mixed $data, string $field): array
    {
        if (!is_array($data)) {
            throw new InvalidScheduleConstraint("slot_difficulty.{$field} must be an object");
        }

        $result = [];
        foreach ($data as $weekdayCode => $entries) {
            $weekday = is_string($weekdayCode) ? Weekday::tryFrom($weekdayCode) : null;
            if ($weekday === null) {
                throw new InvalidScheduleConstraint(
                    "Unknown slot_difficulty.{$field} weekday: {$weekdayCode}"
                );
            }
            if (!is_array($entries)) {
                throw new InvalidScheduleConstraint(
                    "slot_difficulty.{$field}.{$weekdayCode} must be an object"
                );
            }

            foreach ($entries as $lessonNumber => $value) {
                $number = self::parseLessonNumber($lessonNumber);
                if (!self::isNumber($value) || (float) $value < 0.0) {
                    throw new InvalidScheduleConstraint(
                        "slot_difficulty.{$field}.{$weekdayCode}.{$lessonNumber} must be a non-negative number"
                    );
                }

                $result[$weekday->value][$number] = (float) $value;
            }
        }

        $ordered = [];
        foreach (Weekday::cases() as $weekday) {
            if (!isset($result[$weekday->value])) {
                continue;
            }
            $entries = $result[$weekday->value];
            ksort($entries, SORT_NUMERIC);
            $ordered[$weekday->value] = $entries;
        }

        return $ordered;
    }

    /**
     * @param int|string $lessonNumber
     */
    private static function parseLessonNumber(int|string $lessonNumber): int
    {
        if (is_int($lessonNumber)) {
            $number = $lessonNumber;
        } elseif (is_string($lessonNumber) && ctype_digit($lessonNumber)) {
            $number = (int) $lessonNumber;
        } else {
            throw new InvalidScheduleConstraint(
                'slot_difficulty lesson number must be a positive integer'
            );
        }

        if ($number < 1 || $number > self::MAX_LESSON_NUMBER) {
            throw new InvalidScheduleConstraint(
                'slot_difficulty lesson number must be between 1 and ' . self::MAX_LESSON_NUMBER
            );
        }

        return $number;
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && !is_bool($value);
    }

    /**
     * @param array<string, array<int, float>> $matrix
     * @return array<string, array<string, float>>
     */
    private function normalizeForOutput(array $matrix): array
    {
        $result = [];
        foreach ($matrix as $weekday => $entries) {
            $day = [];
            foreach ($entries as $lessonNumber => $value) {
                $day[(string) $lessonNumber] = $value;
            }
            $result[$weekday] = $day;
        }

        return $result;
    }
}
