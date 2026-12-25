<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Правила домена (learn_domains.rules, формат v1, docs/scheduler.md §2.4.2).
 *
 * Разрешающие слои объединяются (union), запреты сильнее любого разрешения:
 *  - availability — недельные дни/окна (по умолчанию Пн–Пт 08:00–14:00);
 *  - available_date_ranges — доступные диапазоны дат;
 *  - exceptions — доступные конкретные даты/слоты конкретных дат;
 *  - unavailable_date_ranges / unavailable_dates — запрещённые даты;
 *  - unavailable_slots — запрещённые слоты конкретных дат;
 *  - limits.max_minutes_per_day — дневная ёмкость домена в минутах;
 *  - limits.max_lessons_per_day — максимум уроков домена в день (общий);
 *  - limits.max_lessons_per_week — максимум уроков домена в неделю;
 *  - limits.min_lessons_per_day — цель по минимуму уроков в день;
 *  - limits.max_weight_per_day / max_weight_per_week — предел нагрузки;
 *  - limits.by_weekday — переопределения max/min уроков и max веса по дням;
 *    для всех лимитов и целей 0 означает «не учитывать»;
 *  - slot_difficulty — жёсткий потолок и целевой вес урока по слоту;
 *  - constraints — максимум уроков подряд, окна и последовательная нагрузка;
 *  - fill_mode — режим заполнения (free | compact | start | end | full);
 *  - subjects — предметные ограничения;
 *  - availability_mode — явный способ слотов: windows | lessons_breaks
 *    (отсутствие — legacy-окна);
 *  - lesson_schedule — расписание уроков по неделям цикла (для lessons_breaks);
 *  - periodical — настройки периодичности расписания домена;
 *  - cycleOverrides — ручные правки n-недельного штампа периодичного домена
 *    (перенос/удаление/добавление уроков с полным приоритетом над правилами).
 */
final readonly class ScheduleRules
{
    public const array FILL_MODES = ['free', 'compact', 'start', 'end', 'full'];

    /**
     * @param list<SubjectConstraint> $subjects
     * @param array<string, array{max_lessons?: int, min_lessons?: int, max_weight?: float}> $weekdayLimits
     */
    private function __construct(
        private AvailabilityRules $availability,
        private ?int $maxMinutesPerDay,
        private ?int $maxLessonsPerDay,
        private ?int $maxLessonsPerWeek,
        private array $subjects,
        private PeriodicalRules $periodical,
        private ?AvailabilityMode $availabilityMode,
        private ?LessonSchedule $lessonSchedule,
        private bool $periodicalExplicit,
        private array $holidays,
        private int $minLessonsPerDay,
        private float $maxWeightPerDay,
        private float $maxWeightPerWeek,
        private array $weekdayLimits,
        private SlotDifficultyProfile $difficultyProfile,
        private SchedulingConstraints $constraints,
        private CycleOverrides $cycleOverrides,
        private string $fillMode = 'free',
    ) {
        if (!in_array($fillMode, self::FILL_MODES, true)) {
            throw new InvalidScheduleConstraint("Unknown fill_mode: {$fillMode}");
        }

        // Нельзя требовать минимум больше жёсткого максимума уроков.
        foreach (Weekday::cases() as $weekday) {
            $max = $this->maxLessonsPerDayFor($weekday);
            $min = $this->minLessonsPerDayFor($weekday);
            if ($max > 0 && $min > $max) {
                throw new InvalidScheduleConstraint(
                    "limits minimum lessons per day exceeds maximum for {$weekday->value}"
                );
            }
        }

        $hasActiveLimit = ($maxMinutesPerDay !== null && $maxMinutesPerDay > 0)
            || ($maxLessonsPerDay !== null && $maxLessonsPerDay > 0)
            || ($maxLessonsPerWeek !== null && $maxLessonsPerWeek > 0)
            || $maxWeightPerDay > 0.0
            || $maxWeightPerWeek > 0.0;

        foreach ($weekdayLimits as $limit) {
            if (($limit['max_lessons'] ?? 0) > 0 || ($limit['max_weight'] ?? 0.0) > 0.0) {
                $hasActiveLimit = true;
            }
        }

        if (!$hasActiveLimit) {
            throw new InvalidScheduleConstraint(
                'At least one active max limit is required (limits.max_minutes_per_day, max_lessons_per_day, max_lessons_per_week, max_weight_per_day, max_weight_per_week or weekday max limit must be greater than 0)'
            );
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, [
            'version',
            'availability',
            'available_date_ranges',
            'exceptions',
            'unavailable_date_ranges',
            'unavailable_dates',
            'unavailable_slots',
            'limits',
            'subjects',
            'periodical',
            'availability_mode',
            'lesson_schedule',
            'holidays',
            'slot_difficulty',
            'constraints',
            'fill_mode',
            'cycleOverrides',
        ]);

        if (!array_key_exists('version', $data) || $data['version'] !== 1) {
            throw new InvalidScheduleConstraint('Schedule rules require "version": 1');
        }

        $availability = $data['availability'] ?? [];
        $exceptions = $data['exceptions'] ?? [];
        $availableDateRanges = $data['available_date_ranges'] ?? [];
        $unavailableDateRanges = $data['unavailable_date_ranges'] ?? [];
        $unavailableDates = $data['unavailable_dates'] ?? [];
        $unavailableSlots = $data['unavailable_slots'] ?? [];

        foreach ([
            'availability' => $availability,
            'exceptions' => $exceptions,
            'available_date_ranges' => $availableDateRanges,
            'unavailable_date_ranges' => $unavailableDateRanges,
            'unavailable_dates' => $unavailableDates,
            'unavailable_slots' => $unavailableSlots,
        ] as $field => $value) {
            if (!is_array($value)) {
                throw new InvalidScheduleConstraint("{$field} must be an array");
            }
        }

        $holidaysData = $data['holidays'] ?? [];
        if (!is_array($holidaysData)) {
            throw new InvalidScheduleConstraint('holidays must be an array');
        }
        $holidays = [];
        foreach ($holidaysData as $holiday) {
            if (!is_string($holiday)) {
                throw new InvalidScheduleConstraint('Domain holiday must be a date string');
            }
            if (preg_match('/^(\d{2})-(\d{2})$/', $holiday, $matches) === 1) {
                if (!checkdate((int) $matches[1], (int) $matches[2], 2000)) {
                    throw new InvalidScheduleConstraint("Invalid holiday month-day: {$holiday}");
                }
                $holidays[] = $holiday;
                continue;
            }
            $holidays[] = (new LocalDate($holiday))->value;
        }
        $holidays = array_values(array_unique($holidays));

        $limits = $data['limits'] ?? [];
        if (!is_array($limits)) {
            throw new InvalidScheduleConstraint('limits must be an object');
        }
        TimeWindow::assertKnownKeys($limits, [
            'max_minutes_per_day',
            'max_lessons_per_day',
            'max_lessons_per_week',
            'min_lessons_per_day',
            'max_weight_per_day',
            'max_weight_per_week',
            'by_weekday',
        ]);

        $maxMinutes = $limits['max_minutes_per_day'] ?? null;
        if ($maxMinutes !== null) {
            if (!is_int($maxMinutes) || $maxMinutes < 0 || $maxMinutes > 1440) {
                throw new InvalidScheduleConstraint('max_minutes_per_day must be between 0 and 1440');
            }
        }

        $maxLessonsPerDay = $limits['max_lessons_per_day'] ?? null;
        if ($maxLessonsPerDay !== null
            && (!is_int($maxLessonsPerDay) || $maxLessonsPerDay < 0)
        ) {
            throw new InvalidScheduleConstraint('max_lessons_per_day must be a non-negative integer');
        }

        $maxLessonsPerWeek = $limits['max_lessons_per_week'] ?? null;
        if ($maxLessonsPerWeek !== null
            && (!is_int($maxLessonsPerWeek) || $maxLessonsPerWeek < 0)
        ) {
            throw new InvalidScheduleConstraint('max_lessons_per_week must be a non-negative integer');
        }

        $minLessonsPerDay = $limits['min_lessons_per_day'] ?? 0;
        if (!is_int($minLessonsPerDay) || $minLessonsPerDay < 0) {
            throw new InvalidScheduleConstraint('min_lessons_per_day must be a non-negative integer');
        }

        $maxWeightPerDay = self::nonNegativeNumber($limits['max_weight_per_day'] ?? 0, 'max_weight_per_day');
        $maxWeightPerWeek = self::nonNegativeNumber($limits['max_weight_per_week'] ?? 0, 'max_weight_per_week');
        $weekdayLimits = self::parseWeekdayLimits($limits['by_weekday'] ?? []);

        $subjectsData = $data['subjects'] ?? [];
        if (!is_array($subjectsData)) {
            throw new InvalidScheduleConstraint('subjects must be an array');
        }

        $periodicalData = $data['periodical'] ?? [];
        if (!is_array($periodicalData)) {
            throw new InvalidScheduleConstraint('periodical must be an object');
        }
        $periodical = PeriodicalRules::fromArray($periodicalData);

        $availabilityMode = null;
        $modeExplicit = array_key_exists('availability_mode', $data);
        if ($modeExplicit) {
            if (!is_string($data['availability_mode'])) {
                throw new InvalidScheduleConstraint('availability_mode must be a string');
            }
            $modeValue = strtolower($data['availability_mode']);
            $availabilityMode = match ($modeValue) {
                'windows', 'ranges', 'intervals' => AvailabilityMode::Windows,
                'lessons_breaks', 'lessons', 'lessons/breaks' => AvailabilityMode::LessonsBreaks,
                default => throw new InvalidScheduleConstraint(
                    "Unknown availability_mode: {$data['availability_mode']}"
                ),
            };
        }

        $lessonSchedule = null;
        if (array_key_exists('lesson_schedule', $data) && $data['lesson_schedule'] !== null) {
            if (!is_array($data['lesson_schedule'])) {
                throw new InvalidScheduleConstraint('lesson_schedule must be an object');
            }
            $lessonSchedule = LessonSchedule::fromArray($data['lesson_schedule']);
        }

        if ($availabilityMode === null && $lessonSchedule !== null) {
            $availabilityMode = AvailabilityMode::LessonsBreaks;
        }

        if ($lessonSchedule !== null
            && $lessonSchedule->weekdays === null
            && is_array($availability)
            && $availability !== []
        ) {
            $weekdays = [];
            foreach ($availability as $entry) {
                if (!is_array($entry) || !isset($entry['weekdays']) || !is_array($entry['weekdays'])) {
                    continue;
                }
                foreach ($entry['weekdays'] as $code) {
                    if (!is_string($code)) {
                        continue;
                    }
                    $weekday = Weekday::tryFrom($code);
                    if ($weekday !== null) {
                        $weekdays[$weekday->value] = $weekday;
                    }
                }
            }
            if ($weekdays !== []) {
                $ordered = [];
                foreach (Weekday::cases() as $weekday) {
                    if (isset($weekdays[$weekday->value])) {
                        $ordered[] = $weekday;
                    }
                }
                $lessonSchedule = new LessonSchedule($lessonSchedule->weeks, $ordered);
            }
        }

        if ($availabilityMode === AvailabilityMode::LessonsBreaks) {
            if ($lessonSchedule === null) {
                throw new InvalidScheduleConstraint(
                    'availability_mode lessons_breaks requires lesson_schedule'
                );
            }
            if (!$periodical->enabled) {
                throw new InvalidScheduleConstraint(
                    'availability_mode lessons_breaks requires periodical.enabled = true'
                );
            }
        }

        if ($availabilityMode === AvailabilityMode::Windows) {
            if ($lessonSchedule !== null) {
                throw new InvalidScheduleConstraint(
                    'availability_mode windows must not contain lesson_schedule'
                );
            }
            if ($periodical->enabled && $modeExplicit) {
                throw new InvalidScheduleConstraint(
                    'Periodical domain supports only lessons_breaks availability'
                );
            }
        }

        if ($lessonSchedule !== null && count($lessonSchedule->weeks) > 1) {
            $periodical = new PeriodicalRules(
                enabled: $periodical->enabled,
                period: PeriodicityPeriod::Week,
                periodLength: count($lessonSchedule->weeks),
            );
        }

        $difficultyProfile = SlotDifficultyProfile::empty();
        if (array_key_exists('slot_difficulty', $data)) {
            if (!is_array($data['slot_difficulty'])) {
                throw new InvalidScheduleConstraint('slot_difficulty must be an object');
            }
            $difficultyProfile = SlotDifficultyProfile::fromArray($data['slot_difficulty']);
        }

        $constraints = SchedulingConstraints::none();
        if (array_key_exists('constraints', $data)) {
            if (!is_array($data['constraints'])) {
                throw new InvalidScheduleConstraint('constraints must be an object');
            }
            $constraints = SchedulingConstraints::fromArray($data['constraints']);
        }

        $fillMode = $data['fill_mode'] ?? 'free';
        if (!is_string($fillMode) || !in_array($fillMode, self::FILL_MODES, true)) {
            throw new InvalidScheduleConstraint('fill_mode must be one of: ' . implode(', ', self::FILL_MODES));
        }

        $cycleOverrides = CycleOverrides::empty();
        if (array_key_exists('cycleOverrides', $data)) {
            $cycleOverrides = CycleOverrides::fromArray($data['cycleOverrides']);
        }

        return new self(
            AvailabilityRules::fromArray(
                availability: $availability,
                exceptions: $exceptions,
                availableDateRanges: $availableDateRanges,
                unavailableDateRanges: $unavailableDateRanges,
                unavailableDates: $unavailableDates,
                unavailableSlots: $unavailableSlots,
                additive: true,
            ),
            $maxMinutes,
            $maxLessonsPerDay,
            $maxLessonsPerWeek,
            array_map(static function (mixed $subject): SubjectConstraint {
                if (!is_array($subject)) {
                    throw new InvalidScheduleConstraint('Subject entry must be an object');
                }

                return SubjectConstraint::fromArray($subject);
            }, array_values($subjectsData)),
            $periodical,
            $availabilityMode,
            $lessonSchedule,
            array_key_exists('periodical', $data),
            $holidays,
            $minLessonsPerDay,
            $maxWeightPerDay,
            $maxWeightPerWeek,
            $weekdayLimits,
            $difficultyProfile,
            $constraints,
            $cycleOverrides,
            $fillMode,
        );
    }

    /**
     * Правило по умолчанию: доступность Пн–Пт 08:00–14:00 из §1 и не более
     * 6 уроков в день (docs/scheduler.md §1, §2.3.4).
     */
    public static function defaultForDomain(
        int $maxMinutesPerDay = 0,
        int $maxLessonsPerDay = 6,
        int $maxLessonsPerWeek = 0,
    ): self
    {
        $defaultAvailability = new AvailabilityRules(
            weekly: [
                new AvailabilityDay(
                    weekdays: [
                        Weekday::Monday,
                        Weekday::Tuesday,
                        Weekday::Wednesday,
                        Weekday::Thursday,
                        Weekday::Friday,
                    ],
                    windows: [new TimeWindow(8 * 60, 14 * 60)],
                ),
            ],
        );

        $defaultLessonSchedule = new LessonSchedule(
            weeks: [
                new LessonWeek(
                    startMinute: 8 * 60,
                    lessons: array_fill(0, 6, new LessonPeriod()),
                ),
            ],
            weekdays: [
                Weekday::Monday,
                Weekday::Tuesday,
                Weekday::Wednesday,
                Weekday::Thursday,
                Weekday::Friday,
            ],
        );

        return new self(
            $defaultAvailability,
            $maxMinutesPerDay,
            $maxLessonsPerDay,
            $maxLessonsPerWeek,
            [],
            PeriodicalRules::default(),
            AvailabilityMode::LessonsBreaks,
            $defaultLessonSchedule,
            true,
            [],
            0,
            0.0,
            0.0,
            [],
            SlotDifficultyProfile::empty(),
            SchedulingConstraints::none(),
            CycleOverrides::empty(),
            'free',
        );
    }

    public function availability(): AvailabilityRules
    {
        return $this->availability;
    }

    public function maxMinutesPerDay(): ?int
    {
        return $this->maxMinutesPerDay;
    }

    public function maxLessonsPerDay(): int
    {
        return $this->maxLessonsPerDay ?? 0;
    }

    public function maxLessonsPerWeek(): int
    {
        return $this->maxLessonsPerWeek ?? 0;
    }

    public function maxLessonsPerDayFor(Weekday $weekday): int
    {
        return $this->weekdayLimits[$weekday->value]['max_lessons']
            ?? $this->maxLessonsPerDay
            ?? 0;
    }

    public function minLessonsPerDay(): int
    {
        return $this->minLessonsPerDay;
    }

    public function minLessonsPerDayFor(Weekday $weekday): int
    {
        return $this->weekdayLimits[$weekday->value]['min_lessons']
            ?? $this->minLessonsPerDay;
    }

    public function maxWeightPerDay(): float
    {
        return $this->maxWeightPerDay;
    }

    public function maxWeightPerDayFor(Weekday $weekday): float
    {
        return $this->weekdayLimits[$weekday->value]['max_weight']
            ?? $this->maxWeightPerDay;
    }

    public function maxWeightPerWeek(): float
    {
        return $this->maxWeightPerWeek;
    }

    public function difficultyProfile(): SlotDifficultyProfile
    {
        return $this->difficultyProfile;
    }

    public function constraints(): SchedulingConstraints
    {
        return $this->constraints;
    }

    public function fillMode(): string
    {
        return $this->fillMode;
    }

    public function periodical(): PeriodicalRules
    {
        return $this->periodical;
    }

    /**
     * Ручные правки n-недельного штампа (learn_domains.rules.cycleOverrides).
     */
    public function cycleOverrides(): CycleOverrides
    {
        return $this->cycleOverrides;
    }

    /**
     * Копия правил с заменённым набором ручных правок штампа.
     */
    public function withCycleOverrides(CycleOverrides $cycleOverrides): self
    {
        if ($cycleOverrides === $this->cycleOverrides) {
            return $this;
        }

        return new self(
            $this->availability,
            $this->maxMinutesPerDay,
            $this->maxLessonsPerDay,
            $this->maxLessonsPerWeek,
            $this->subjects,
            $this->periodical,
            $this->availabilityMode,
            $this->lessonSchedule,
            $this->periodicalExplicit,
            $this->holidays,
            $this->minLessonsPerDay,
            $this->maxWeightPerDay,
            $this->maxWeightPerWeek,
            $this->weekdayLimits,
            $this->difficultyProfile,
            $this->constraints,
            $cycleOverrides,
            $this->fillMode,
        );
    }

    public function availabilityMode(): ?AvailabilityMode
    {
        return $this->availabilityMode;
    }

    public function maxLessonBreakMinutes(): int
    {
        $schedule = $this->lessonSchedule ?? $this->legacyPeriodicLessonSchedule();
        if ($schedule === null) {
            return 0;
        }

        $max = 0;
        foreach ($schedule->weeks as $week) {
            foreach ($week->lessons as $lesson) {
                $max = max($max, $lesson->breakAfter);
            }
            foreach ($week->days as $day) {
                foreach ($day->lessons as $lesson) {
                    $max = max($max, $lesson->breakAfter);
                }
            }
        }

        return $max;
    }

    public function lessonSchedule(): ?LessonSchedule
    {
        return $this->lessonSchedule;
    }

    /**
     * @return list<string>
     */
    public function holidays(): array
    {
        return $this->holidays;
    }

    public function periodicalExplicit(): bool
    {
        return $this->periodicalExplicit;
    }

    /**
     * Для ранее сохранённых периодичных правил без lesson_schedule выводим
     * слоты по дефолтным урокам 40 минут / перерыв 5 минут в пределах окон
     * availability.
     */
    public function legacyPeriodicLessonSchedule(): ?LessonSchedule
    {
        if (!$this->periodical->enabled || !$this->periodicalExplicit) {
            return null;
        }

        $weekdays = [];
        $minStart = null;
        $maxEnd = null;

        foreach ($this->availability->weekly as $day) {
            foreach ($day->weekdays as $weekday) {
                $weekdays[$weekday->value] = $weekday;
            }
            foreach ($day->windows as $window) {
                $minStart = $minStart === null
                    ? $window->startMinute
                    : min($minStart, $window->startMinute);
                $maxEnd = $maxEnd === null
                    ? $window->endMinute
                    : max($maxEnd, $window->endMinute);
            }
        }

        if ($weekdays === []) {
            return null;
        }

        $minStart ??= 8 * 60;
        $maxEnd ??= 14 * 60;

        $lessons = [];
        $cursor = $minStart;
        while ($cursor + LessonPeriod::DEFAULT_DURATION <= $maxEnd) {
            $lessons[] = new LessonPeriod();
            $cursor += LessonPeriod::DEFAULT_DURATION + LessonPeriod::DEFAULT_BREAK;
        }

        if ($lessons === []) {
            return null;
        }

        $ordered = [];
        foreach (Weekday::cases() as $weekday) {
            if (isset($weekdays[$weekday->value])) {
                $ordered[] = $weekday;
            }
        }

        return new LessonSchedule(
            [new LessonWeek($minStart, $lessons)],
            $ordered,
        );
    }

    /**
     * Копия правил без предметных ограничений.
     *
     * Нужна песочнице: виртуальные курсы не имеют реального object_id, поэтому
     * subjects домена к ним не применяются (docs/scheduler-api-spec.md §4.4).
     * Остальные правила домена сохраняются.
     */
    public function withoutSubjects(): self
    {
        if ($this->subjects === []) {
            return $this;
        }

        return new self(
            $this->availability,
            $this->maxMinutesPerDay,
            $this->maxLessonsPerDay,
            $this->maxLessonsPerWeek,
            [],
            $this->periodical,
            $this->availabilityMode,
            $this->lessonSchedule,
            $this->periodicalExplicit,
            $this->holidays,
            $this->minLessonsPerDay,
            $this->maxWeightPerDay,
            $this->maxWeightPerWeek,
            $this->weekdayLimits,
            $this->difficultyProfile,
            $this->constraints,
            $this->cycleOverrides,
            $this->fillMode,
        );
    }

    /**
     * @return list<SubjectConstraint>
     */
    public function subjects(): array
    {
        return $this->subjects;
    }

    /**
     * @return list<SubjectConstraint>
     */
    public function matchingSubjects(PlanObject $object): array
    {
        return array_values(array_filter(
            $this->subjects,
            static fn (SubjectConstraint $subject): bool => $subject->matches($object),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = ['version' => 1] + $this->availability->toArray();
        if ($this->availabilityMode !== null) {
            $result['availability_mode'] = $this->availabilityMode->value;
        }
        if ($this->lessonSchedule !== null) {
            $result['lesson_schedule'] = $this->lessonSchedule->toArray();
        }
        $result['periodical'] = $this->periodical->toArray();
        $result['holidays'] = $this->holidays;

        $limits = [];
        if ($this->maxMinutesPerDay !== null) {
            $limits['max_minutes_per_day'] = $this->maxMinutesPerDay;
        }
        if ($this->maxLessonsPerDay !== null) {
            $limits['max_lessons_per_day'] = $this->maxLessonsPerDay;
        }
        if ($this->maxLessonsPerWeek !== null) {
            $limits['max_lessons_per_week'] = $this->maxLessonsPerWeek;
        }
        if ($this->minLessonsPerDay > 0) {
            $limits['min_lessons_per_day'] = $this->minLessonsPerDay;
        }
        if ($this->maxWeightPerDay > 0.0) {
            $limits['max_weight_per_day'] = $this->maxWeightPerDay;
        }
        if ($this->maxWeightPerWeek > 0.0) {
            $limits['max_weight_per_week'] = $this->maxWeightPerWeek;
        }
        if ($this->weekdayLimits !== []) {
            $byWeekday = [];
            foreach ($this->weekdayLimits as $weekday => $entry) {
                $values = [];
                if (array_key_exists('max_lessons', $entry)) {
                    $values['max_lessons'] = $entry['max_lessons'];
                }
                if (array_key_exists('min_lessons', $entry)) {
                    $values['min_lessons'] = $entry['min_lessons'];
                }
                if (array_key_exists('max_weight', $entry)) {
                    $values['max_weight'] = $entry['max_weight'];
                }
                $byWeekday[$weekday] = $values;
            }
            $limits['by_weekday'] = $byWeekday;
        }
        if ($limits !== []) {
            $result['limits'] = $limits;
        }

        if (!$this->difficultyProfile->isEmpty()) {
            $result['slot_difficulty'] = $this->difficultyProfile->toArray();
        }
        if (!$this->constraints->isEmpty()) {
            $result['constraints'] = $this->constraints->toArray();
        }
        if ($this->fillMode !== 'free') {
            $result['fill_mode'] = $this->fillMode;
        }

        if ($this->subjects !== []) {
            $result['subjects'] = array_map(
                static fn (SubjectConstraint $subject): array => $subject->toArray(),
                $this->subjects,
            );
        }

        if (!$this->cycleOverrides->isEmpty()) {
            $result['cycleOverrides'] = $this->cycleOverrides->toArray();
        }

        return $result;
    }

    /**
     * @param mixed $value
     */
    private static function nonNegativeNumber(mixed $value, string $field): float
    {
        if ((!is_int($value) && !is_float($value)) || is_bool($value)) {
            throw new InvalidScheduleConstraint("{$field} must be a number");
        }

        $number = (float) $value;
        if (!is_finite($number) || $number < 0.0) {
            throw new InvalidScheduleConstraint("{$field} must be a non-negative number");
        }

        return $number;
    }

    /**
     * @param mixed $data
     * @return array<string, array{max_lessons?: int, min_lessons?: int, max_weight?: float}>
     */
    private static function parseWeekdayLimits(mixed $data): array
    {
        if (!is_array($data)) {
            throw new InvalidScheduleConstraint('limits.by_weekday must be an object');
        }

        $result = [];
        foreach ($data as $weekdayCode => $entry) {
            $weekday = is_string($weekdayCode) ? Weekday::tryFrom($weekdayCode) : null;
            if ($weekday === null) {
                throw new InvalidScheduleConstraint("Unknown limits.by_weekday day: {$weekdayCode}");
            }
            if (!is_array($entry)) {
                throw new InvalidScheduleConstraint("limits.by_weekday.{$weekdayCode} must be an object");
            }

            TimeWindow::assertKnownKeys($entry, ['max_lessons', 'min_lessons', 'max_weight']);

            $normalized = [];
            if (array_key_exists('max_lessons', $entry)) {
                if (!is_int($entry['max_lessons']) || $entry['max_lessons'] < 0) {
                    throw new InvalidScheduleConstraint(
                        "limits.by_weekday.{$weekdayCode}.max_lessons must be a non-negative integer"
                    );
                }
                $normalized['max_lessons'] = $entry['max_lessons'];
            }
            if (array_key_exists('min_lessons', $entry)) {
                if (!is_int($entry['min_lessons']) || $entry['min_lessons'] < 0) {
                    throw new InvalidScheduleConstraint(
                        "limits.by_weekday.{$weekdayCode}.min_lessons must be a non-negative integer"
                    );
                }
                $normalized['min_lessons'] = $entry['min_lessons'];
            }
            if (array_key_exists('max_weight', $entry)) {
                $normalized['max_weight'] = self::nonNegativeNumber(
                    $entry['max_weight'],
                    "limits.by_weekday.{$weekdayCode}.max_weight",
                );
            }

            $result[$weekday->value] = $normalized;
        }

        return $result;
    }
}
