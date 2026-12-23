<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * План-специфичные ограничения (plane_schedules.rules, формат v1,
 * docs/scheduler.md §2.4.3).
 *
 * [] — допустимое значение «нет план-специфичных ограничений».
 *
 * Hard: exceptions, max_lessons_per_day, max_lessons_per_week,
 * aggregation (size, min_days_between, min_lessons_between), weeklyRhythm.
 * Ограничение доступности по дням недели (availability) в правилах плана
 * отсутствует — доступность задаётся только правилами домена и его календарём.
 * weeklyRhythm приоритетнее min_days_between; сам min_days_between считается
 * по календарным дням.
 * Soft: preferences.day_position / week_position (value 0..1 + weight).
 *
 * manualSchedules — ручные постановки уроков, обладающие наивысшим приоритетом
 * (docs/scheduler.md §2.4.3).
 */
final readonly class PlanRules
{
    private function __construct(
        private AvailabilityRules $exceptions,
        private ?int $maxLessonsPerDay,
        private ?int $maxLessonsPerWeek,
        private LessonAggregation $aggregation,
        private ?PositionPreference $dayPosition,
        private ?PositionPreference $weekPosition,
        private WeeklyRhythm $weeklyRhythm,
        private ManualSchedules $manualSchedules,
    ) {}

    public static function none(): self
    {
        return new self(
            new AvailabilityRules(),
            null,
            null,
            LessonAggregation::default(),
            null,
            null,
            WeeklyRhythm::empty(),
            ManualSchedules::empty(),
        );
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if ($data === []) {
            return self::none();
        }

        TimeWindow::assertKnownKeys($data, [
            'version',
            'exceptions',
            'limits',
            'aggregation',
            'preferences',
            'weeklyRhythm',
            'manualSchedules',
        ]);

        if (!array_key_exists('version', $data) || $data['version'] !== 1) {
            throw new InvalidScheduleConstraint('Plan rules require "version": 1');
        }

        $exceptions = $data['exceptions'] ?? [];
        if (!is_array($exceptions)) {
            throw new InvalidScheduleConstraint('exceptions must be an array');
        }

        $limits = $data['limits'] ?? [];
        if (!is_array($limits)) {
            throw new InvalidScheduleConstraint('limits must be an object');
        }
        TimeWindow::assertKnownKeys($limits, ['max_lessons_per_day', 'max_lessons_per_week']);

        $maxLessonsPerDay = $limits['max_lessons_per_day'] ?? null;
        if ($maxLessonsPerDay !== null
            && (!is_int($maxLessonsPerDay) || $maxLessonsPerDay < 1)
        ) {
            throw new InvalidScheduleConstraint('max_lessons_per_day must be a positive integer');
        }

        $maxLessonsPerWeek = $limits['max_lessons_per_week'] ?? null;
        if ($maxLessonsPerWeek !== null
            && (!is_int($maxLessonsPerWeek) || $maxLessonsPerWeek < 1)
        ) {
            throw new InvalidScheduleConstraint('max_lessons_per_week must be a positive integer');
        }

        $aggregationData = $data['aggregation'] ?? [];
        if (!is_array($aggregationData)) {
            throw new InvalidScheduleConstraint('aggregation must be an object');
        }
        $aggregation = LessonAggregation::fromArray($aggregationData);

        $preferences = $data['preferences'] ?? [];
        if (!is_array($preferences)) {
            throw new InvalidScheduleConstraint('preferences must be an object');
        }
        TimeWindow::assertKnownKeys($preferences, ['day_position', 'week_position']);

        $dayPosition = null;
        if (array_key_exists('day_position', $preferences)) {
            if (!is_array($preferences['day_position'])) {
                throw new InvalidScheduleConstraint('preferences.day_position must be an object');
            }
            $dayPosition = PositionPreference::fromArray($preferences['day_position']);
        }

        $weekPosition = null;
        if (array_key_exists('week_position', $preferences)) {
            if (!is_array($preferences['week_position'])) {
                throw new InvalidScheduleConstraint('preferences.week_position must be an object');
            }
            $weekPosition = PositionPreference::fromArray($preferences['week_position']);
        }

        $weeklyRhythmData = $data['weeklyRhythm'] ?? [];
        if (!is_array($weeklyRhythmData)) {
            throw new InvalidScheduleConstraint('weeklyRhythm must be an object');
        }

        $manualSchedulesData = $data['manualSchedules'] ?? [];
        if (!is_array($manualSchedulesData)) {
            throw new InvalidScheduleConstraint('manualSchedules must be an object');
        }

        return new self(
            AvailabilityRules::fromArray([], $exceptions),
            $maxLessonsPerDay,
            $maxLessonsPerWeek,
            $aggregation,
            $dayPosition,
            $weekPosition,
            WeeklyRhythm::fromArray($weeklyRhythmData),
            ManualSchedules::fromArray($manualSchedulesData),
        );
    }

    public function exceptions(): AvailabilityRules
    {
        return $this->exceptions;
    }

    public function maxLessonsPerDay(): ?int
    {
        return $this->maxLessonsPerDay;
    }

    public function maxLessonsPerWeek(): ?int
    {
        return $this->maxLessonsPerWeek;
    }

    public function aggregation(): LessonAggregation
    {
        return $this->aggregation;
    }

    public function dayPosition(): ?PositionPreference
    {
        return $this->dayPosition;
    }

    public function weekPosition(): ?PositionPreference
    {
        return $this->weekPosition;
    }

    public function weeklyRhythm(): WeeklyRhythm
    {
        return $this->weeklyRhythm;
    }

    public function hasWeeklyRhythm(): bool
    {
        return !$this->weeklyRhythm->isEmpty();
    }

    public function manualSchedules(): ManualSchedules
    {
        return $this->manualSchedules;
    }

    /**
     * Копия правил без ручных постановок (используется при включении
     * периодичности домена — ручные перестановки уроков отменяются).
     */
    public function withoutManualSchedules(): self
    {
        if ($this->manualSchedules->isEmpty()) {
            return $this;
        }

        return new self(
            $this->exceptions,
            $this->maxLessonsPerDay,
            $this->maxLessonsPerWeek,
            $this->aggregation,
            $this->dayPosition,
            $this->weekPosition,
            $this->weeklyRhythm,
            ManualSchedules::empty(),
        );
    }

    public function isEmpty(): bool
    {
        return $this->exceptions->isEmpty()
            && $this->maxLessonsPerDay === null
            && $this->maxLessonsPerWeek === null
            && $this->aggregation->isDefault()
            && $this->dayPosition === null
            && $this->weekPosition === null
            && $this->weeklyRhythm->isEmpty()
            && $this->manualSchedules->isEmpty();
    }

    /**
     * @return array<mixed>
     */
    public function toArray(): array
    {
        if ($this->isEmpty()) {
            return [];
        }

        $result = ['version' => 1] + $this->exceptions->toArray();

        $limits = [];
        if ($this->maxLessonsPerDay !== null) {
            $limits['max_lessons_per_day'] = $this->maxLessonsPerDay;
        }
        if ($this->maxLessonsPerWeek !== null) {
            $limits['max_lessons_per_week'] = $this->maxLessonsPerWeek;
        }
        if ($limits !== []) {
            $result['limits'] = $limits;
        }

        if (!$this->aggregation->isDefault()) {
            $result['aggregation'] = $this->aggregation->toArray();
        }

        $preferences = [];
        if ($this->dayPosition !== null) {
            $preferences['day_position'] = $this->dayPosition->toArray();
        }
        if ($this->weekPosition !== null) {
            $preferences['week_position'] = $this->weekPosition->toArray();
        }
        if ($preferences !== []) {
            $result['preferences'] = $preferences;
        }

        if (!$this->weeklyRhythm->isEmpty()) {
            $result['weeklyRhythm'] = $this->weeklyRhythm->toArray();
        }

        if (!$this->manualSchedules->isEmpty()) {
            $result['manualSchedules'] = $this->manualSchedules->toArray();
        }

        return $result;
    }
}
