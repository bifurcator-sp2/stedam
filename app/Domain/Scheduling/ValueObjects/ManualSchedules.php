<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Ручные постановки уроков из plane_schedules.rules.manualSchedules
 * (docs/scheduler.md §2.4.3).
 *
 * Ключ — «<идентификатор курса>:<номер урока>», значение — ISO 8601 момент
 * начала урока с таймзоной. Для реального плана идентификатор курса —
 * object_id, для виртуального плана песочницы — его key.
 *
 * Один план относится к одному курсу, поэтому в его правилах допускаются
 * только записи этого курса.
 */
final readonly class ManualSchedules
{
    /**
     * @param array<int|string, array<int, DateTimeImmutable>> $byCourse
     */
    private function __construct(private array $byCourse) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<int|string, array<int, DateTimeImmutable>> $byCourse */
        $byCourse = [];

        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidScheduleConstraint(
                    'manualSchedules keys must be "<courseId>:<lessonNumber>"'
                );
            }

            $separator = strrpos($key, ':');
            if ($separator === false || $separator === 0) {
                throw new InvalidScheduleConstraint(
                    'manualSchedules keys must be "<courseId>:<lessonNumber>"'
                );
            }

            $courseKey = substr($key, 0, $separator);
            $lessonKey = substr($key, $separator + 1);

            if ($lessonKey === '' || !ctype_digit($lessonKey)) {
                throw new InvalidScheduleConstraint(
                    'manualSchedules lesson number must be a positive integer'
                );
            }

            $lessonNumber = (int) $lessonKey;
            if ($lessonNumber < 1) {
                throw new InvalidScheduleConstraint(
                    'manualSchedules lesson number must be a positive integer'
                );
            }

            if (isset($byCourse[$courseKey][$lessonNumber])) {
                throw new InvalidScheduleConstraint(
                    "Duplicate manual schedule for course {$courseKey} lesson {$lessonNumber}"
                );
            }

            $byCourse[$courseKey][$lessonNumber] = self::parseStart($value);
        }

        return new self($byCourse);
    }

    public function isEmpty(): bool
    {
        return $this->byCourse === [];
    }

    /**
     * @return list<string>
     */
    public function courseKeys(): array
    {
        return array_map(
            static fn (int|string $courseKey): string => (string) $courseKey,
            array_keys($this->byCourse),
        );
    }

    /**
     * Ручные постановки одного курса.
     *
     * Если в правилах есть записи другого курса — это ошибка контекста плана.
     *
     * @return array<int, DateTimeImmutable> номер урока => начало
     */
    public function entriesForCourse(string $courseKey): array
    {
        foreach (array_keys($this->byCourse) as $key) {
            if ((string) $key !== $courseKey) {
                throw new InvalidScheduleConstraint(
                    "manualSchedules contains lesson placements for another course: {$key}"
                );
            }
        }

        return $this->byCourse[$courseKey] ?? [];
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $utc = new DateTimeZone('UTC');
        $result = [];

        foreach ($this->byCourse as $courseKey => $lessons) {
            ksort($lessons, SORT_NUMERIC);

            foreach ($lessons as $lessonNumber => $start) {
                $result[$courseKey . ':' . $lessonNumber] = $start
                    ->setTimezone($utc)
                    ->format(DATE_ATOM);
            }
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    private static function parseStart(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new InvalidScheduleConstraint(
                'manualSchedules start must be an ISO 8601 datetime with timezone'
            );
        }

        foreach ([DATE_ATOM, 'Y-m-d\TH:iP', 'Y-m-d\TH:i:s.uP'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $value);

            if ($parsed === false) {
                continue;
            }

            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            return $parsed->setTimezone(new DateTimeZone('UTC'));
        }

        throw new InvalidScheduleConstraint(
            'manualSchedules start must be an ISO 8601 datetime with timezone'
        );
    }
}
