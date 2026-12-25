<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LessonAggregation;
use App\Domain\Scheduling\ValueObjects\LessonWeight;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\OccupiedSlot;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlannedLesson;
use App\Domain\Scheduling\ValueObjects\PlannedSchedule;
use App\Domain\Scheduling\ValueObjects\PositionPreference;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\SequenceWeightLimit;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use App\Domain\Scheduling\Trace\BlockSearchTrace;
use App\Domain\Scheduling\Trace\ScheduleTrace;
use App\Domain\Scheduling\Trace\SearchAttemptTrace;
use App\Domain\Scheduling\ValueObjects\Weekday;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Планировщик учебного плана (docs/scheduler.md §2.5.1, §2.5.3).
 *
 * Раскладывает уроки курса по порядку в свободные слоты. Hard-ограничения:
 * доступность домена/плана, дневная/недельная ёмкость плана, агрегация уроков
 * в блоки, минимальные расстояния между блоками, доменные лимиты по весам и
 * профиль сложности слотов, а также структурные ограничения (уроки подряд,
 * окна, последовательная нагрузка). Мягкие предпочтения (позиция блока,
 * `fill_mode`, целевые веса слотов и цель минимума уроков) максимизируют
 * score; при равенстве выбирается более ранняя дата/слот. Уроки не меняют
 * порядок и не пропускаются.
 */
final class CoursePlanner
{
    private Timezone $timezone;

    private ScheduleRules $rules;

    private PlanObject $object;

    private PlanRules $planRules;

    /** @var list<OccupiedSlot> */
    private array $occupied = [];

    /** @var array<string, int> */
    private array $occupiedLessonsByDate = [];

    /** @var array<string, int> */
    private array $occupiedLessonsByWeek = [];

    /** @var array<string, array<int, float>> */
    private array $occupiedOrdinalsByDate = [];

    /** @var array<string, float> */
    private array $occupiedWeightsByDate = [];

    /** @var array<string, float> */
    private array $occupiedWeightsByWeek = [];

    /** @var array<string, array<int, float>> */
    private array $ownOrdinalsByDate = [];

    /** @var array<string, float> */
    private array $ownWeightsByDate = [];

    /** @var array<string, float> */
    private array $ownWeightsByWeek = [];

    /** @var list<float> */
    private array $lessonWeights = [];

    private ?int $domainMaxLessonsPerWeek = null;

    private int $maxBreakMinutes = 0;

    private DateTimeImmutable $dateFrom;

    private LocalDate $startDate;

    /** @var array<string, list<TimeInterval>> */
    private array $daySlotsCache = [];

    /** @var array<string, array<int, int>> */
    private array $domainSlotOrdinalsCache = [];

    /** @var array<string, array{0: int, 1: int}> */
    private array $weekScaleCache = [];

    private ?PositionPreference $dayPreference = null;

    private ?PositionPreference $weekPreference = null;

    private bool $hasScoring = false;

    /** @var list<string> */
    private array $comments = [];

    public function __construct(private readonly SchedulePlanner $schedulePlanner) {}

    /**
     * @param list<int> $lessonIds упорядоченные уроки курса
     * @param list<OccupiedSlot> $occupied уже занятые слоты домена
     * @param array<int, DateTimeImmutable> $manualStarts ручные постановки
     *        (номер урока с 1 => начало). Их слоты должны быть в $occupied;
     *        метод дополнительно добавляет их к $occupied, если вызывающий
     *        код не сделал этого.
     * @param ScheduleTrace|null $trace подробная трасса только для запроса
     *        объяснения слота; в штатном планировании не передаётся.
     * @param list<float|null> $lessonWeights веса уроков в порядке lessonIds;
     *        null — вес не задан, берётся LessonWeight::DEFAULT.
     */
    public function plan(
        array $lessonIds,
        DateTimeImmutable $dateFrom,
        int $durationHours,
        PlanRules $planRules,
        ScheduleRules $rules,
        PlanObject $object,
        Timezone $timezone,
        array $occupied = [],
        int $horizonDays = 730,
        array $manualStarts = [],
        ?ScheduleTrace $trace = null,
        array $lessonWeights = [],
    ): PlannedSchedule {
        if ($lessonIds === []) {
            throw InvalidPlan::emptyCourse($object->objectId);
        }
        if ($durationHours <= 0) {
            throw InvalidPlan::nonPositiveDuration();
        }
        if ($durationHours < count($lessonIds)) {
            throw InvalidPlan::durationTooShort(count($lessonIds), $durationHours);
        }
        if ($horizonDays < 1) {
            throw new InvalidScheduleConstraint('Planning horizon must be at least one day');
        }

        $this->timezone = $timezone;
        $this->rules = $rules;
        $this->object = $object;
        $this->planRules = $planRules;
        $this->dateFrom = $dateFrom;
        $this->startDate = LocalDate::fromDateTime($dateFrom, $timezone->toDateTimeZone());
        $this->daySlotsCache = [];
        $this->domainSlotOrdinalsCache = [];
        $this->weekScaleCache = [];
        $this->occupied = [];
        $this->occupiedLessonsByDate = [];
        $this->occupiedLessonsByWeek = [];
        $this->occupiedOrdinalsByDate = [];
        $this->occupiedWeightsByDate = [];
        $this->occupiedWeightsByWeek = [];
        $this->ownOrdinalsByDate = [];
        $this->ownWeightsByDate = [];
        $this->ownWeightsByWeek = [];
        $this->lessonWeights = [];
        foreach (array_values($lessonIds) as $weightIndex => $lessonId) {
            $this->lessonWeights[$weightIndex] = LessonWeight::resolve(
                $lessonWeights[$weightIndex] ?? null
            );
        }

        $this->dayPreference = $planRules->dayPosition();
        if ($this->dayPreference === null) {
            $this->dayPreference = match ($rules->fillMode()) {
                'start' => new PositionPreference(0.0, 1.0),
                'end' => new PositionPreference(1.0, 1.0),
                default => null,
            };
        }
        $this->weekPreference = $planRules->weekPosition();
        $this->hasScoring = ($this->dayPreference !== null && $this->dayPreference->weight > 0.0)
            || ($this->weekPreference !== null && $this->weekPreference->weight > 0.0)
            || $rules->difficultyProfile()->hasPreferred()
            || in_array($rules->fillMode(), ['compact'], true)
            || $this->hasMinLessonGoal($rules);
        $this->comments = [];
        if ($trace !== null) {
            $trace->setHasWeeklyRhythm(!$planRules->weeklyRhythm()->isEmpty());
        }
        $tz = $timezone->toDateTimeZone();

        $manualStarts = $this->validateManualStarts($manualStarts, count($lessonIds), $dateFrom);

        /** @var array<int, PlannedLesson> $manualByIndex */
        $manualByIndex = [];
        /** @var list<TimeInterval> $manualIntervals */
        $manualIntervals = [];
        /** @var list<float> $manualIntervalWeights */
        $manualIntervalWeights = [];

        foreach ($manualStarts as $lessonNumber => $start) {
            $index = $lessonNumber - 1;
            $interval = ManualScheduleIntervals::forStart($start);
            $manualByIndex[$index] = new PlannedLesson(
                $lessonIds[$index],
                $interval,
                $this->lessonWeights[$index],
            );
            $manualIntervals[] = $interval;
            $manualIntervalWeights[] = $this->lessonWeights[$index];

            if ($trace !== null) {
                $utc = new DateTimeZone('UTC');
                $trace->addManualStart(
                    lessonNumber: $lessonNumber,
                    startLocal: $interval->start->setTimezone($tz)->format('Y-m-d H:i'),
                    endLocal: $interval->end->setTimezone($tz)->format('Y-m-d H:i'),
                    startIso: $interval->start->setTimezone($utc)->format(DATE_ATOM),
                    endIso: $interval->end->setTimezone($utc)->format(DATE_ATOM),
                );
            }
        }

        foreach ($manualIntervals as $manualIndex => $manualInterval) {
            if (!$this->containsInterval($occupied, $manualInterval)) {
                $occupied[] = new OccupiedSlot(
                    $manualInterval,
                    $manualIntervalWeights[$manualIndex],
                );
            }
        }

        $this->occupied = $occupied;

        $domainMaxPerWeek = $rules->maxLessonsPerWeek();
        $this->domainMaxLessonsPerWeek = $domainMaxPerWeek > 0 ? $domainMaxPerWeek : null;
        $this->maxBreakMinutes = $rules->maxLessonBreakMinutes();
        $this->indexOccupiedLessons();

        $horizonEnd = $this->startDate->addDays($horizonDays - 1);
        $aggregation = $planRules->aggregation();
        $maxPerDay = $planRules->maxLessonsPerDay();
        $maxPerWeek = $planRules->maxLessonsPerWeek();

        $this->addPlanRuleComments(
            planRules: $planRules,
            manualStarts: $manualStarts,
            aggregation: $aggregation,
            maxPerDay: $maxPerDay,
            maxPerWeek: $maxPerWeek,
        );

        /** @var array<int, PlannedLesson> $autoByIndex */
        $autoByIndex = [];
        /** @var array<string, int> $lessonsByDate */
        $lessonsByDate = [];
        /** @var array<string, int> $lessonsByWeek */
        $lessonsByWeek = [];

        // Ручные уроки — дополнительные уроки курса в своих днях. Они
        // занимают физические слоты (уже добавлены в occupied), но не
        // расходуют плановые лимиты max_lessons_per_day/week: автоматические
        // уроки планируются с полным лимитом.
        //
        // При weeklyRhythm автоматическое расписание строится для полного
        // состава курса, а ручной урок заменяет только своё автоматическое
        // вхождение: остальные автоматические уроки не сдвигаются, в исходном
        // месте остаётся свободный слот. Без weeklyRhythm сохраняется
        // естественный порядок: автоуроки до/после ручного раскладываются
        // отдельными отрезками с границами по времени.
        /**
         * @var list<array{
         *     indices: list<int>,
         *     notBefore: DateTimeImmutable,
         *     notAfter: ?DateTimeImmutable
         * }> $segments
         */
        $segments = [];
        $hasWeeklyRhythm = !$planRules->weeklyRhythm()->isEmpty();

        if ($hasWeeklyRhythm) {
            // При недельной ритмичности автоматическое расписание строится для
            // полного состава курса, как если бы все уроки были
            // автоматическими. Ручные слоты при этом зарезервированы в
            // occupied. В конце ручной урок заменяет только своё автоматическое
            // вхождение: остальные ритмичные уроки не сдвигаются, а в исходном
            // месте ручного урока остаётся свободный слот.
            $segmentIndices = array_keys($lessonIds);

            $segments[] = [
                'indices' => $segmentIndices,
                'notBefore' => $dateFrom,
                'notAfter' => null,
            ];
        } else {
            /** @var list<int> $segmentIndices */
            $segmentIndices = [];
            $previousManualEnd = null;

            foreach ($lessonIds as $index => $lessonId) {
                if (isset($manualByIndex[$index])) {
                    if ($segmentIndices !== []) {
                        $segments[] = [
                            'indices' => $segmentIndices,
                            'notBefore' => $previousManualEnd ?? $dateFrom,
                            'notAfter' => $manualByIndex[$index]->interval->start,
                        ];
                        $segmentIndices = [];
                    }

                    $previousManualEnd = $manualByIndex[$index]->interval->end;

                    continue;
                }

                $segmentIndices[] = $index;
            }

            if ($segmentIndices !== []) {
                $segments[] = [
                    'indices' => $segmentIndices,
                    'notBefore' => $previousManualEnd ?? $dateFrom,
                    'notAfter' => null,
                ];
            }
        }

        foreach ($segments as $segment) {
            $indices = $segment['indices'];
            $total = count($indices);
            $lessonIndex = 0;
            $previousDate = null;
            $previousEnd = null;

            $scanStartDate = LocalDate::fromDateTime($segment['notBefore'], $tz);
            if ($scanStartDate->isBefore($this->startDate)) {
                $scanStartDate = $this->startDate;
            }

            $segmentHorizonEnd = $horizonEnd;
            if ($segment['notAfter'] !== null) {
                $deadlineDate = LocalDate::fromDateTime($segment['notAfter'], $tz);
                if ($deadlineDate->isBefore($segmentHorizonEnd)) {
                    $segmentHorizonEnd = $deadlineDate;
                }
            }

            while ($lessonIndex < $total) {
                $blockSize = min($aggregation->size, $total - $lessonIndex);

                $blockTrace = null;
                if ($trace !== null) {
                    $requestedLessonNumbers = [];
                    for ($offset = 0; $offset < $blockSize; $offset++) {
                        $requestedLessonNumbers[] = $indices[$lessonIndex + $offset] + 1;
                    }

                    $blockTrace = new BlockSearchTrace(
                        requestedLessonNumbers: $requestedLessonNumbers,
                        requestedSize: $blockSize,
                    );
                    $trace->addBlock($blockTrace);
                }

                /** @var list<float> $blockWeights */
                $blockWeights = [];
                for ($offset = 0; $offset < $blockSize; $offset++) {
                    $blockWeights[] = $this->lessonWeights[$indices[$lessonIndex + $offset]];
                }

                $placement = $this->findPlacement(
                    blockSize: $blockSize,
                    blockWeights: $blockWeights,
                    aggregation: $aggregation,
                    previousDate: $previousDate,
                    previousEnd: $previousEnd,
                    lessonsByDate: $lessonsByDate,
                    lessonsByWeek: $lessonsByWeek,
                    maxPerDay: $maxPerDay,
                    maxPerWeek: $maxPerWeek,
                    horizonEnd: $segmentHorizonEnd,
                    scanStartDate: $scanStartDate,
                    notBefore: $segment['notBefore'],
                    notAfter: $segment['notAfter'],
                    trace: $blockTrace,
                );

                if ($placement === null) {
                    throw InvalidPlan::planningHorizonExceeded($horizonDays);
                }

                /** @var LocalDate $date */
                $date = $placement['date'];
                /** @var list<TimeInterval> $blockSlots */
                $blockSlots = $placement['slots'];
                /** @var string $weekKey */
                $weekKey = $placement['weekKey'];

                $placedCount = count($blockSlots);

                if ($blockTrace !== null) {
                    $placedLessonNumbers = [];
                    for ($offset = 0; $offset < $placedCount; $offset++) {
                        $placedLessonNumbers[] = $indices[$lessonIndex + $offset] + 1;
                    }
                    $blockTrace->setPlacedLessonNumbers($placedLessonNumbers);
                }

                foreach ($blockSlots as $offset => $slot) {
                    $originalIndex = $indices[$lessonIndex + $offset];
                    $autoByIndex[$originalIndex] = new PlannedLesson(
                        $lessonIds[$originalIndex],
                        $slot,
                        $blockWeights[$offset],
                    );
                }

                $this->recordOwnPlacement($date, $blockSlots, $blockWeights, $placedCount);

                $lessonsByDate[$date->value] = ($lessonsByDate[$date->value] ?? 0) + $placedCount;
                $lessonsByWeek[$weekKey] = ($lessonsByWeek[$weekKey] ?? 0) + $placedCount;

                if ($placedCount < $blockSize) {
                    $this->addComment($this->partialWeekComment(
                        indices: $indices,
                        lessonIndex: $lessonIndex,
                        blockSize: $blockSize,
                        placedCount: $placedCount,
                        date: $date,
                    ));
                }

                $previousDate = $date;
                $previousEnd = $blockSlots[$placedCount - 1]->end;
                $lessonIndex += $placedCount;
            }
        }

        // Возвращаем вхождения в порядке уроков курса: от этого порядка
        // зависит часть существующей логики (например, первый урок плана).
        /** @var list<PlannedLesson> $occurrences */
        $occurrences = [];

        foreach ($lessonIds as $index => $lessonId) {
            if (isset($manualByIndex[$index])) {
                $occurrences[] = $manualByIndex[$index];
                continue;
            }

            if (!isset($autoByIndex[$index])) {
                throw new InvalidScheduleConstraint(
                    "Lesson {$lessonId} was not placed for either manual or automatic schedule"
                );
            }

            $occurrences[] = $autoByIndex[$index];
        }

        $dateTo = null;
        foreach ($occurrences as $occurrence) {
            if ($dateTo === null
                || $occurrence->interval->end->getTimestamp() > $dateTo->getTimestamp()
            ) {
                $dateTo = $occurrence->interval->end;
            }
        }

        if ($dateTo === null) {
            throw new InvalidScheduleConstraint('Planned schedule must contain at least one lesson');
        }

        return new PlannedSchedule($occurrences, $dateTo, $this->comments);
    }

    /**
     * @param array<int, DateTimeImmutable> $manualStarts
     */
    private function addPlanRuleComments(
        PlanRules $planRules,
        array $manualStarts,
        LessonAggregation $aggregation,
        ?int $maxPerDay,
        ?int $maxPerWeek,
    ): void {
        $weeklyRhythm = $planRules->weeklyRhythm();
        $hasWeeklyRhythm = !$weeklyRhythm->isEmpty();

        if ($manualStarts !== []) {
            $lessonNumbers = array_map('intval', array_keys($manualStarts));
            sort($lessonNumbers, SORT_NUMERIC);
            $list = $this->formatLessonList($lessonNumbers);

            if ($hasWeeklyRhythm) {
                $this->addComment(
                    "Ручные постановки ({$list}) имеют приоритет и являются ручной коррекцией автоматического расписания: автоматическое расписание строится для полного состава курса, а ручной урок заменяет только своё автоматическое вхождение (в исходном месте остаётся свободный слот) и добавляется в указанный слот. Остальные автоматические уроки не сдвигаются; ручной урок может оказаться вне порядка номеров и выходить за рамки доступности и лимитов. Физические слоты и дневная ёмкость домена при этом учитываются."
                );
            } else {
                $this->addComment(
                    "Ручные постановки ({$list}) имеют приоритет и являются дополнительными уроками курса в своих днях: они могут выходить за рамки доступности и лимитов и не расходуют `max_lessons_per_day` / `max_lessons_per_week` для автоматических уроков. Физические слоты и дневная ёмкость домена при этом учитываются. Автоматические уроки сохраняют естественный порядок, размещаются до/после ручных, а агрегаты не пересекают ручные уроки (поэтому на границе с ручным блок может быть неполным)."
                );
            }
        }

        if (!$weeklyRhythm->isEmpty()) {
            $patternParts = [];

            foreach ($weeklyRhythm->toArray() as $weekdayCode => $starts) {
                $label = Weekday::from($weekdayCode)->shortLabel();

                $patternParts[] = $starts === []
                    ? $label . ' — любой старт'
                    : $label . ' — ' . implode(', ', $starts);
            }

            $this->addComment(
                'Недельная ритмичность стартов агрегатов: '
                . implode('; ', $patternParts)
                . '. Номера уроков (если заданы) считаются по дневной сетке домена. Автоматические агрегаты начинаются только в разрешённых днях/позициях; ритм повторяется каждую неделю, а свободная недельная ёмкость вне ритма не заполняется.'
            );
        }

        if ($aggregation->size > 1) {
            $this->addComment(
                "Уроки объединяются в агрегаты по {$aggregation->size}: агрегат не разрывается и переносится целиком, если не помещается в день или дневную ёмкость. Последний агрегат курса может быть неполным."
            );
        }

        if ($maxPerWeek !== null) {
            $lessonsWord = $maxPerWeek === 1 ? 'урока' : 'уроков';
            $comment = "Не более {$maxPerWeek} {$lessonsWord} в неделю.";

            if ($aggregation->size > 1) {
                $comment .= ' Если остаток недели меньше размера агрегата, в неделю помещается только часть агрегата.';
            }

            $this->addComment($comment);
        }

        if ($maxPerDay !== null) {
            $lessonsWord = $maxPerDay === 1 ? 'урока' : 'уроков';
            $this->addComment("Не более {$maxPerDay} {$lessonsWord} в день.");
        }

        if ($aggregation->minDaysBetween > 0) {
            if (!$weeklyRhythm->isEmpty()) {
                $this->addComment(
                    'Недельная ритмичность имеет приоритет над `min_days_between`: минимальный промежуток между агрегатами по дням не применяется.'
                );
            } else {
                $daysText = $aggregation->minDaysBetween === 1
                    ? 'календарного дня'
                    : 'календарных дней';

                $this->addComment(
                    "Между агрегатами требуется не менее {$aggregation->minDaysBetween} {$daysText}."
                );
            }
        }

        if ($aggregation->minLessonsBetween > 0) {
            $hoursText = $aggregation->minLessonsBetween === 1 ? 'часа' : 'часов';

            $this->addComment(
                "Между агрегатами в пределах одного дня требуется не менее {$aggregation->minLessonsBetween} {$hoursText}."
            );
        }
    }

    /**
     * @param list<int> $indices
     */
    private function partialWeekComment(
        array $indices,
        int $lessonIndex,
        int $blockSize,
        int $placedCount,
        LocalDate $date,
    ): string {
        $first = $indices[$lessonIndex] + 1;
        $requestedLast = $indices[$lessonIndex + $blockSize - 1] + 1;
        $placedLast = $indices[$lessonIndex + $placedCount - 1] + 1;
        $weekStart = $date->startOfWeek();
        $weekEnd = $weekStart->addDays(6);

        $placedText = $placedCount === 1
            ? 'помещён только урок ' . $this->formatLessonRange($first, $placedLast)
            : 'помещены только уроки ' . $this->formatLessonRange($first, $placedLast);

        return "Из-за недельного лимита агрегат уроков "
            . $this->formatLessonRange($first, $requestedLast)
            . " не полностью поместился в неделю {$weekStart->value}—{$weekEnd->value}: "
            . "в эту неделю {$placedText}; остальные уроки будут планироваться начиная со следующей недели.";
    }

    /**
     * @param list<int> $lessonNumbers
     */
    private function formatLessonList(array $lessonNumbers): string
    {
        return implode(
            ', ',
            array_map(
                static fn (int $lessonNumber): string => "№{$lessonNumber}",
                $lessonNumbers,
            ),
        );
    }

    private function formatLessonRange(int $first, int $last): string
    {
        return $first === $last
            ? "№{$first}"
            : "№{$first}–{$last}";
    }

    private function addComment(string $comment): void
    {
        if (!in_array($comment, $this->comments, true)) {
            $this->comments[] = $comment;
        }
    }

    /**
     * @param array<int, DateTimeImmutable> $manualStarts
     * @return array<int, DateTimeImmutable>
     */
    private function validateManualStarts(
        array $manualStarts,
        int $lessonCount,
        DateTimeImmutable $dateFrom,
    ): array {
        $validated = [];

        foreach ($manualStarts as $lessonNumber => $start) {
            if (!is_int($lessonNumber)
                || $lessonNumber < 1
                || $lessonNumber > $lessonCount
            ) {
                throw new InvalidScheduleConstraint(
                    "Manual lesson number must be between 1 and {$lessonCount}"
                );
            }

            if (!$start instanceof DateTimeImmutable) {
                throw new InvalidScheduleConstraint('Manual lesson start must be a datetime');
            }

            if ($start->getTimestamp() < $dateFrom->getTimestamp()) {
                throw new InvalidScheduleConstraint(
                    'Manual lesson start must not be before plan date_from'
                );
            }

            $validated[$lessonNumber] = $start;
        }

        ksort($validated, SORT_NUMERIC);

        $intervals = [];
        $previousEnd = null;

        foreach ($validated as $start) {
            if ($previousEnd !== null
                && $start->getTimestamp() < $previousEnd->getTimestamp()
            ) {
                throw new InvalidScheduleConstraint(
                    'Manual lesson starts must preserve lesson order'
                );
            }

            $interval = ManualScheduleIntervals::forStart($start);
            $intervals[] = $interval;
            $previousEnd = $interval->end;
        }

        ManualScheduleIntervals::assertNoOverlaps($intervals);

        return $validated;
    }

    /**
     * @param list<OccupiedSlot> $occupied
     */
    private function containsInterval(array $occupied, TimeInterval $interval): bool
    {
        foreach ($occupied as $existing) {
            if ($existing->interval->equals($interval)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, int> $lessonsByDate
     * @param array<string, int> $lessonsByWeek
     * @return array{date: LocalDate, slots: list<TimeInterval>, weekKey: string}|null
     */
    private function findPlacement(
        int $blockSize,
        array $blockWeights,
        LessonAggregation $aggregation,
        ?LocalDate $previousDate,
        ?DateTimeImmutable $previousEnd,
        array $lessonsByDate,
        array $lessonsByWeek,
        ?int $maxPerDay,
        ?int $maxPerWeek,
        LocalDate $horizonEnd,
        LocalDate $scanStartDate,
        DateTimeImmutable $notBefore,
        ?DateTimeImmutable $notAfter,
        ?BlockSearchTrace $trace = null,
        string $traceKind = 'normal',
    ): ?array {
        $scanStart = $previousDate ?? $scanStartDate;
        if ($scanStart->isAfter($horizonEnd)) {
            return null;
        }

        // Если в неделе, с которой начинается поиск, осталось меньше
        // недельной ёмкости, чем нужно на полный агрегат, сначала пытаемся
        // заполнить остаток этой недели. Это жёстче мягких предпочтений:
        // «последний агрегат недели» не переносится целиком на следующую.
        $startWeekKey = $scanStart->startOfWeek()->value;
        $remainingInStartWeek = $this->remainingWeekLessons(
            $startWeekKey,
            $lessonsByWeek,
            $maxPerWeek,
        );

        if ($remainingInStartWeek !== null) {
            if ($remainingInStartWeek > 0 && $remainingInStartWeek < $blockSize) {
                $weekEnd = $scanStart->startOfWeek()->addDays(6);
                $restrictedHorizon = $weekEnd->isBefore($horizonEnd)
                    ? $weekEnd
                    : $horizonEnd;

                $partial = $this->findPlacement(
                    blockSize: $remainingInStartWeek,
                    blockWeights: array_slice($blockWeights, 0, $remainingInStartWeek),
                    aggregation: $aggregation,
                    previousDate: $previousDate,
                    previousEnd: $previousEnd,
                    lessonsByDate: $lessonsByDate,
                    lessonsByWeek: $lessonsByWeek,
                    maxPerDay: $maxPerDay,
                    maxPerWeek: $maxPerWeek,
                    horizonEnd: $restrictedHorizon,
                    scanStartDate: $scanStartDate,
                    notBefore: $notBefore,
                    notAfter: $notAfter,
                    trace: $trace,
                    traceKind: 'week_remainder',
                );

                if ($partial !== null) {
                    return $partial;
                }
            }
        }

        $attempt = null;
        $attemptTz = null;
        if ($trace !== null) {
            $attemptTz = $this->timezone->toDateTimeZone();
            $attempt = new SearchAttemptTrace(
                blockSize: $blockSize,
                kind: $traceKind,
                searchStartDate: $scanStart->value,
                horizonEnd: $horizonEnd->value,
                previousDate: $previousDate?->value,
                notBefore: $notBefore->setTimezone($attemptTz)->format('Y-m-d H:i'),
                notAfter: $notAfter?->setTimezone($attemptTz)->format('Y-m-d H:i'),
                scoring: $this->hasScoring,
            );
            $trace->addAttempt($attempt);
        }

        $hasWeeklyRhythm = !$this->planRules->weeklyRhythm()->isEmpty();
        $minDaysBetween = $hasWeeklyRhythm ? 0 : $aggregation->minDaysBetween;
        $best = null;
        $bestCandidateIndex = null;
        $bestScore = 0.0;
        $maxPossibleScore = 0.0;
        if ($this->dayPreference !== null) {
            $maxPossibleScore += $this->dayPreference->weight;
        }
        if ($this->weekPreference !== null) {
            $maxPossibleScore += $this->weekPreference->weight;
        }
        if ($this->rules->difficultyProfile()->hasPreferred()) {
            $maxPossibleScore += $blockSize;
        }
        if ($this->rules->fillMode() === 'compact') {
            $maxPossibleScore += 1.0;
        }
        if ($this->hasMinLessonGoal($this->rules)) {
            $maxPossibleScore += 1.0;
        }

        for ($date = $scanStart; !$date->isAfter($horizonEnd); $date = $date->addDays(1)) {
            $dayAllowed = true;
            if ($previousDate !== null) {
                if ($date->equals($previousDate)) {
                    $dayAllowed = $minDaysBetween === 0;
                } else {
                    // Учитываются все календарные дни, включая выходные и
                    // праздники: между датами блоков должно быть не менее
                    // minDaysBetween полных календарных дней.
                    $dayAllowed = $previousDate->daysUntil($date) > $minDaysBetween;
                }
            }

            if (!$dayAllowed) {
                if ($attempt !== null) {
                    $calendarDaysBetween = $previousDate !== null
                        ? max(0, $previousDate->daysUntil($date)) - 1
                        : 0;

                    $message = $date->equals($previousDate)
                        ? "День отклонён по `min_days_between`: новый агрегат не начинается в день предыдущего блока (требуется календарных дней между агрегатами: {$minDaysBetween})."
                        : "День отклонён по `min_days_between`: календарных дней между агрегатами {$calendarDaysBetween}, требуется {$minDaysBetween}.";

                    $attempt->skipDate(
                        $date->value,
                        $date->weekday()->shortLabel(),
                        $message,
                    );
                }

                continue;
            }

            $daySlots = $this->slotsForDate($date, $notBefore, $notAfter);
            if ($daySlots === []) {
                $attempt?->skipDate(
                    $date->value,
                    $date->weekday()->shortLabel(),
                    'Нет доступных слотов: день закрыт правилами доступности/плана или слоты заняты/поглощены дневной ёмкостью.',
                );
                continue;
            }

            $usedDay = $lessonsByDate[$date->value] ?? 0;
            $weekKey = $date->startOfWeek()->value;
            $usedWeek = $lessonsByWeek[$weekKey] ?? 0;

            // Если недельная ёмкость не вмещает полный агрегат, в этой
            // неделе размещаем его поместившуюся часть (не меньше одного
            // урока), а остальные уроки продолжаем планировать со следующей
            // недели. Ограничение по дню при этом по-прежнему жёсткое:
            // уменьшение размера блока допускается только из-за недели.
            $effectiveBlockSize = $blockSize;
            $remainingWeek = $this->remainingWeekLessons($weekKey, $lessonsByWeek, $maxPerWeek);
            if ($remainingWeek !== null) {
                if ($remainingWeek <= 0) {
                    $limitText = $maxPerWeek !== null
                        ? "лимит плана {$maxPerWeek}"
                        : "лимит домена {$this->domainMaxLessonsPerWeek}";

                    $attempt?->skipDate(
                        $date->value,
                        $date->weekday()->shortLabel(),
                        "День отклонён по `max_lessons_per_week`: в неделе уроков {$usedWeek}, {$limitText}.",
                    );
                    continue;
                }

                $effectiveBlockSize = min($blockSize, $remainingWeek);
            }

            if ($maxPerDay !== null && $usedDay + $effectiveBlockSize > $maxPerDay) {
                $attempt?->skipDate(
                    $date->value,
                    $date->weekday()->shortLabel(),
                    "День отклонён по `max_lessons_per_day`: в дне уроков {$usedDay}, лимит {$maxPerDay}; блок запрашивает {$effectiveBlockSize}.",
                );
                continue;
            }

            /** @var list<float> $candidateWeights */
            $candidateWeights = array_slice($blockWeights, 0, $effectiveBlockSize);
            $candidateWeightSum = array_sum($candidateWeights);

            $domainMaxLessonsPerDay = $this->rules->maxLessonsPerDayFor($date->weekday());
            if ($domainMaxLessonsPerDay > 0) {
                $domainUsedDay = $usedDay + ($this->occupiedLessonsByDate[$date->value] ?? 0);

                if ($domainUsedDay + $effectiveBlockSize > $domainMaxLessonsPerDay) {
                    $attempt?->skipDate(
                        $date->value,
                        $date->weekday()->shortLabel(),
                        "День отклонён по `max_lessons_per_day` домена: в дне уроков {$domainUsedDay}, лимит {$domainMaxLessonsPerDay}; блок запрашивает {$effectiveBlockSize}.",
                    );
                    continue;
                }
            }

            $maxWeightDay = $this->rules->maxWeightPerDayFor($date->weekday());
            if ($maxWeightDay > 0.0) {
                $usedWeightDay = ($this->occupiedWeightsByDate[$date->value] ?? 0.0)
                    + ($this->ownWeightsByDate[$date->value] ?? 0.0)
                    + $candidateWeightSum;
                if ($usedWeightDay > $maxWeightDay + 1e-9) {
                    $attempt?->skipDate(
                        $date->value,
                        $date->weekday()->shortLabel(),
                        "День отклонён по `max_weight_per_day`: нагрузка {$usedWeightDay}, лимит {$maxWeightDay}.",
                    );
                    continue;
                }
            }

            $maxWeightWeek = $this->rules->maxWeightPerWeek();
            if ($maxWeightWeek > 0.0) {
                $usedWeightWeek = ($this->occupiedWeightsByWeek[$weekKey] ?? 0.0)
                    + ($this->ownWeightsByWeek[$weekKey] ?? 0.0)
                    + $candidateWeightSum;
                if ($usedWeightWeek > $maxWeightWeek + 1e-9) {
                    $attempt?->skipDate(
                        $date->value,
                        $date->weekday()->shortLabel(),
                        "День отклонён по `max_weight_per_week`: нагрузка {$usedWeightWeek}, лимит {$maxWeightWeek}.",
                    );
                    continue;
                }
            }

            $slotCount = count($daySlots);
            if ($slotCount < $effectiveBlockSize) {
                $attempt?->skipDate(
                    $date->value,
                    $date->weekday()->shortLabel(),
                    "День отклонён: слотов {$slotCount}, для блока нужно {$effectiveBlockSize}.",
                );
                continue;
            }

            for ($index = 0; $index + $effectiveBlockSize <= $slotCount; $index++) {
                $firstSlot = $daySlots[$index];

                if ($previousDate !== null
                    && $date->equals($previousDate)
                    && $previousEnd !== null
                ) {
                    $gapSeconds = $firstSlot->start->getTimestamp()
                        - $previousEnd->getTimestamp();
                    $requiredSeconds = $aggregation->minLessonsBetween * 3600;

                    if ($gapSeconds < $requiredSeconds) {
                        if ($attempt !== null) {
                            $attempt->rejectSlot(
                                date: $date->value,
                                weekday: $date->weekday()->shortLabel(),
                                startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                                endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                                effectiveSize: $effectiveBlockSize,
                                reason: 'Старт отклонён по `min_lessons_between`: интервал от предыдущего блока '
                                    . intdiv($gapSeconds, 60)
                                    . ' мин., требуется '
                                    . intdiv($requiredSeconds, 60)
                                    . ' мин.',
                            );
                        }

                        continue;
                    }
                }

                if (!$this->areAdjacentBlock($daySlots, $index, $effectiveBlockSize)) {
                    if ($attempt !== null) {
                        $attempt->rejectSlot(
                            date: $date->value,
                            weekday: $date->weekday()->shortLabel(),
                            startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                            endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                            effectiveSize: $effectiveBlockSize,
                            reason: "Старт отклонён по `aggregation`: слоты блока не идут подряд.",
                        );
                    }

                    continue;
                }

                $ordinals = $this->domainSlotOrdinalsForDate($date);
                $lessonOrdinal = $ordinals[$firstSlot->start->getTimestamp()] ?? null;

                if (!$this->planRules->weeklyRhythm()->isEmpty()
                    && ($lessonOrdinal === null
                        || !$this->planRules->weeklyRhythm()->allows(
                            $date->weekday(),
                            $lessonOrdinal,
                        ))
                ) {
                    if ($attempt !== null) {
                        $attempt->rejectSlot(
                            date: $date->value,
                            weekday: $date->weekday()->shortLabel(),
                            startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                            endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                            effectiveSize: $effectiveBlockSize,
                            reason: 'Старт отклонён по `weeklyRhythm`: позиция не входит в разрешённые старты.',
                        );
                    }

                    continue;
                }

                $blockSlots = array_slice($daySlots, $index, $effectiveBlockSize);
                $blockOrdinals = [];
                $blockOrdinalWeights = [];
                $profileAllowed = true;
                $profile = $this->rules->difficultyProfile();

                if (!$profile->isEmpty()) {
                    foreach ($blockSlots as $offset => $slot) {
                        $ordinal = $ordinals[$slot->start->getTimestamp()] ?? null;
                        $blockOrdinals[$offset] = $ordinal;
                        if ($ordinal === null) {
                            continue;
                        }

                        if ($profile->isForbidden($date->weekday(), $ordinal)) {
                            $profileAllowed = false;
                            break;
                        }

                        $maxWeight = $profile->maxWeight($date->weekday(), $ordinal);
                        if ($maxWeight !== null
                            && $maxWeight > 0.0
                            && $candidateWeights[$offset] > $maxWeight + 1e-9
                        ) {
                            $profileAllowed = false;
                            break;
                        }

                        $blockOrdinalWeights[$ordinal] = $candidateWeights[$offset];
                    }
                } else {
                    foreach ($blockSlots as $offset => $slot) {
                        $ordinal = $ordinals[$slot->start->getTimestamp()] ?? null;
                        $blockOrdinals[$offset] = $ordinal;
                        if ($ordinal !== null) {
                            $blockOrdinalWeights[$ordinal] = $candidateWeights[$offset];
                        }
                    }
                }

                if (!$profileAllowed) {
                    if ($attempt !== null) {
                        $attempt->rejectSlot(
                            date: $date->value,
                            weekday: $date->weekday()->shortLabel(),
                            startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                            endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                            effectiveSize: $effectiveBlockSize,
                            reason: 'Старт отклонён по `slot_difficulty`: слот запрещён или вес урока выше потолка.',
                        );
                    }

                    continue;
                }

                $constraints = $this->rules->constraints();
                $maxConsecutive = $constraints->maxConsecutiveLessons();
                $maxWindowsDay = $constraints->maxWindowsPerDay();
                $maxWindowsWeek = $constraints->maxWindowsPerWeek();
                $sequence = $constraints->sequence();
                $compact = $this->rules->fillMode() === 'compact';
                $needsDayMetrics = $maxConsecutive > 0
                    || $maxWindowsDay > 0
                    || $maxWindowsWeek > 0
                    || $sequence !== null
                    || $compact;
                $dayWindows = 0;

                if ($needsDayMetrics) {
                    $occupiedAfter = $this->occupiedOrdinalsAfter($date, $blockOrdinalWeights);

                    if ($maxConsecutive > 0
                        && $this->longestConsecutiveRun($occupiedAfter) > $maxConsecutive
                    ) {
                        if ($attempt !== null) {
                            $attempt->rejectSlot(
                                date: $date->value,
                                weekday: $date->weekday()->shortLabel(),
                                startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                                endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                                effectiveSize: $effectiveBlockSize,
                                reason: 'Старт отклонён по `max_consecutive_lessons`: превышено число уроков подряд.',
                            );
                        }

                        continue;
                    }

                    if ($sequence !== null
                        && $this->violatesSequence($occupiedAfter, $sequence)
                    ) {
                        if ($attempt !== null) {
                            $attempt->rejectSlot(
                                date: $date->value,
                                weekday: $date->weekday()->shortLabel(),
                                startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                                endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                                effectiveSize: $effectiveBlockSize,
                                reason: 'Старт отклонён по `sequence`: превышен предел суммарного веса последовательных уроков.',
                            );
                        }

                        continue;
                    }

                    if ($maxWindowsDay > 0 || $compact) {
                        $dayWindows = $this->windowsForDate($date, $blockOrdinalWeights);
                        if ($maxWindowsDay > 0 && $dayWindows > $maxWindowsDay) {
                            if ($attempt !== null) {
                                $attempt->rejectSlot(
                                    date: $date->value,
                                    weekday: $date->weekday()->shortLabel(),
                                    startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                                    endLocal: $firstSlot->end->setTimezone($attemptTz)->format('H:i'),
                                    effectiveSize: $effectiveBlockSize,
                                    reason: 'Старт отклонён по `max_windows_per_day`: превышено число окон.',
                                );
                            }

                            continue;
                        }
                    }

                    if ($maxWindowsWeek > 0
                        && $this->windowsForWeek($date, $blockOrdinalWeights) > $maxWindowsWeek
                    ) {
                        if ($attempt !== null) {
                            $attempt->rejectSlot(
                                date: $date->value,
                                weekday: $date->weekday()->shortLabel(),
                                startLocal: $firstSlot->start->getTimezone($attemptTz)->format('H:i'),
                                endLocal: $blockSlots[count($blockSlots) - 1]
                                    ->end->setTimezone($attemptTz)->format('H:i'),
                                effectiveSize: $effectiveBlockSize,
                                reason: 'Старт отклонён по `max_windows_per_week`: превышено число окон.',
                            );
                        }

                        continue;
                    }
                }

                $score = $this->hasScoring
                    ? $this->scoreCandidate(
                        date: $date,
                        blockSlots: $blockSlots,
                        daySlots: $daySlots,
                        blockWeights: $candidateWeights,
                        blockOrdinals: $blockOrdinals,
                        dayWindows: $dayWindows,
                        lessonsAfterCandidate: $usedDay
                            + ($this->occupiedLessonsByDate[$date->value] ?? 0)
                            + $effectiveBlockSize,
                        effectiveBlockSize: $effectiveBlockSize,
                    )
                    : 0.0;

                $candidateIndex = null;

                if ($attempt !== null) {
                    $lastSlot = $blockSlots[count($blockSlots) - 1];
                    $candidateIndex = $attempt->addCandidate(
                        date: $date->value,
                        weekday: $date->weekday()->shortLabel(),
                        startLocal: $firstSlot->start->setTimezone($attemptTz)->format('H:i'),
                        endLocal: $lastSlot->end->setTimezone($attemptTz)->format('H:i'),
                        startIso: $firstSlot->start->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
                        endIso: $lastSlot->end->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
                        score: $this->hasScoring ? $score : null,
                        effectiveSize: $effectiveBlockSize,
                    );
                }

                if (!$this->hasScoring) {
                    if ($attempt !== null && $candidateIndex !== null) {
                        $attempt->markSelected($candidateIndex);
                    }

                    return [
                        'date' => $date,
                        'slots' => $blockSlots,
                        'weekKey' => $weekKey,
                    ];
                }

                if ($best === null || $score > $bestScore + 1e-12) {
                    $best = [
                        'date' => $date,
                        'slots' => $blockSlots,
                        'weekKey' => $weekKey,
                    ];
                    $bestScore = $score;
                    $bestCandidateIndex = $candidateIndex;

                    if ($bestScore >= $maxPossibleScore - 1e-12) {
                        if ($attempt !== null && $bestCandidateIndex !== null) {
                            $attempt->markSelected($bestCandidateIndex);
                        }

                        return $best;
                    }
                }
            }

        }

        if ($attempt !== null && $bestCandidateIndex !== null) {
            $attempt->markSelected($bestCandidateIndex);
        }

        return $best;
    }

    private function indexOccupiedLessons(): void
    {
        $this->occupiedLessonsByDate = [];
        $this->occupiedLessonsByWeek = [];
        $this->occupiedOrdinalsByDate = [];
        $this->occupiedWeightsByDate = [];
        $this->occupiedWeightsByWeek = [];
        $tz = $this->timezone->toDateTimeZone();

        foreach ($this->occupied as $occupiedSlot) {
            $interval = $occupiedSlot->interval;
            $date = LocalDate::fromDateTime($interval->start, $tz);
            $weekKey = $date->startOfWeek()->value;
            $weight = $occupiedSlot->weight;

            $this->occupiedLessonsByDate[$date->value] =
                ($this->occupiedLessonsByDate[$date->value] ?? 0) + 1;
            $this->occupiedLessonsByWeek[$weekKey] =
                ($this->occupiedLessonsByWeek[$weekKey] ?? 0) + 1;
            $this->occupiedWeightsByDate[$date->value] =
                ($this->occupiedWeightsByDate[$date->value] ?? 0.0) + $weight;
            $this->occupiedWeightsByWeek[$weekKey] =
                ($this->occupiedWeightsByWeek[$weekKey] ?? 0.0) + $weight;

            $ordinals = $this->domainSlotOrdinalsForDate($date);
            $ordinal = $ordinals[$interval->start->getTimestamp()] ?? null;
            if ($ordinal !== null) {
                $this->occupiedOrdinalsByDate[$date->value][$ordinal] =
                    ($this->occupiedOrdinalsByDate[$date->value][$ordinal] ?? 0.0) + $weight;
            }
        }
    }

    /**
     * Учесть автоматически размещённые уроки текущего плана в занятости
     * домена для последующих кандидатов.
     *
     * @param list<TimeInterval> $blockSlots
     * @param list<float> $blockWeights
     */
    private function recordOwnPlacement(
        LocalDate $date,
        array $blockSlots,
        array $blockWeights,
        int $placedCount,
    ): void {
        $ordinals = $this->domainSlotOrdinalsForDate($date);
        $weekKey = $date->startOfWeek()->value;

        for ($offset = 0; $offset < $placedCount; $offset++) {
            $weight = $blockWeights[$offset];
            $this->ownWeightsByDate[$date->value] =
                ($this->ownWeightsByDate[$date->value] ?? 0.0) + $weight;
            $this->ownWeightsByWeek[$weekKey] =
                ($this->ownWeightsByWeek[$weekKey] ?? 0.0) + $weight;

            $ordinal = $ordinals[$blockSlots[$offset]->start->getTimestamp()] ?? null;
            if ($ordinal !== null) {
                $this->ownOrdinalsByDate[$date->value][$ordinal] =
                    ($this->ownOrdinalsByDate[$date->value][$ordinal] ?? 0.0) + $weight;
            }
        }
    }

    private function hasMinLessonGoal(ScheduleRules $rules): bool
    {
        foreach (Weekday::cases() as $weekday) {
            if ($rules->minLessonsPerDayFor($weekday) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, float> $extraOrdinals
     * @return array<int, float>
     */
    private function occupiedOrdinalsAfter(LocalDate $date, array $extraOrdinals): array
    {
        $result = $this->occupiedOrdinalsByDate[$date->value] ?? [];

        foreach ($this->ownOrdinalsByDate[$date->value] ?? [] as $ordinal => $weight) {
            $result[$ordinal] = ($result[$ordinal] ?? 0.0) + $weight;
        }
        foreach ($extraOrdinals as $ordinal => $weight) {
            $result[$ordinal] = ($result[$ordinal] ?? 0.0) + $weight;
        }

        return $result;
    }

    /**
     * @param array<int, float> $occupiedOrdinals
     */
    private function longestConsecutiveRun(array $occupiedOrdinals): int
    {
        if ($occupiedOrdinals === []) {
            return 0;
        }

        $ordinals = array_keys($occupiedOrdinals);
        sort($ordinals, SORT_NUMERIC);

        $longest = 1;
        $current = 1;
        for ($i = 1, $count = count($ordinals); $i < $count; $i++) {
            if ($ordinals[$i] === $ordinals[$i - 1] + 1) {
                $current++;
            } else {
                $current = 1;
            }
            $longest = max($longest, $current);
        }

        return $longest;
    }

    /**
     * @param array<int, float> $occupiedOrdinals
     */
    private function violatesSequence(
        array $occupiedOrdinals,
        SequenceWeightLimit $limit,
    ): bool {
        if ($occupiedOrdinals === []) {
            return false;
        }

        $ordinals = array_keys($occupiedOrdinals);
        sort($ordinals, SORT_NUMERIC);

        $run = [];
        $runs = [];
        foreach ($ordinals as $ordinal) {
            if ($run !== [] && $ordinal !== $run[count($run) - 1] + 1) {
                $runs[] = $run;
                $run = [];
            }
            $run[] = $ordinal;
        }
        if ($run !== []) {
            $runs[] = $run;
        }

        foreach ($runs as $run) {
            $length = count($run);
            if ($length < $limit->size) {
                continue;
            }
            for ($start = 0; $start + $limit->size <= $length; $start++) {
                $sum = 0.0;
                for ($i = 0; $i < $limit->size; $i++) {
                    $sum += $occupiedOrdinals[$run[$start + $i]];
                }
                if ($sum > $limit->maxWeight + 1e-9) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, float> $extraOrdinals
     */
    private function windowsForDate(LocalDate $date, array $extraOrdinals): int
    {
        $ordinalsByTimestamp = $this->domainSlotOrdinalsForDate($date);
        if ($ordinalsByTimestamp === []) {
            return 0;
        }

        $occupied = $this->occupiedOrdinalsAfter($date, $extraOrdinals);
        if ($occupied === []) {
            return 0;
        }

        $profile = $this->rules->difficultyProfile();
        $weekday = $date->weekday();
        $available = [];
        foreach ($ordinalsByTimestamp as $ordinal) {
            if (!$profile->isForbidden($weekday, $ordinal)) {
                $available[$ordinal] = true;
            }
        }

        $occupiedOrdinals = array_keys($occupied);
        $min = min($occupiedOrdinals);
        $max = max($occupiedOrdinals);

        $windows = 0;
        foreach (array_keys($available) as $ordinal) {
            if ($ordinal > $min && $ordinal < $max && !isset($occupied[$ordinal])) {
                $windows++;
            }
        }

        return $windows;
    }

    /**
     * @param array<int, float> $extraOrdinals
     */
    private function windowsForWeek(LocalDate $date, array $extraOrdinals): int
    {
        $weekStart = $date->startOfWeek();
        $windows = 0;

        for ($offset = 0; $offset < 7; $offset++) {
            $day = $weekStart->addDays($offset);
            $windows += $this->windowsForDate(
                $day,
                $day->equals($date) ? $extraOrdinals : [],
            );
        }

        return $windows;
    }

    /**
     * Остаток недельной ёмкости для текущего плана: минимум из лимита плана
     * и доменного лимита с учётом уже размещённых уроков плана и занятых
     * слотов домена. null — ограничения нет.
     *
     * @param array<string, int> $lessonsByWeek
     */
    private function remainingWeekLessons(
        string $weekKey,
        array $lessonsByWeek,
        ?int $maxPerWeek,
    ): ?int {
        $usedByPlan = $lessonsByWeek[$weekKey] ?? 0;

        $remaining = $maxPerWeek !== null ? $maxPerWeek - $usedByPlan : null;

        if ($this->domainMaxLessonsPerWeek !== null) {
            $domainRemaining = $this->domainMaxLessonsPerWeek
                - $usedByPlan
                - ($this->occupiedLessonsByWeek[$weekKey] ?? 0);

            $remaining = $remaining === null
                ? $domainRemaining
                : min($remaining, $domainRemaining);
        }

        return $remaining;
    }

    /**
     * @param list<TimeInterval> $slots
     */
    private function areAdjacentBlock(array $slots, int $startIndex, int $size): bool
    {
        $maxBreakSeconds = $this->maxBreakMinutes * 60;

        for ($i = 1; $i < $size; $i++) {
            $gap = $slots[$startIndex + $i]->start->getTimestamp()
                - $slots[$startIndex + $i - 1]->end->getTimestamp();

            if ($gap < 0 || $gap > $maxBreakSeconds) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<TimeInterval> $blockSlots
     * @param list<TimeInterval> $daySlots
     * @param list<float> $blockWeights
     * @param array<int, int|null> $blockOrdinals
     */
    private function scoreCandidate(
        LocalDate $date,
        array $blockSlots,
        array $daySlots,
        array $blockWeights,
        array $blockOrdinals,
        int $dayWindows,
        int $lessonsAfterCandidate,
        int $effectiveBlockSize,
    ): float {
        $score = 0.0;
        $firstSlot = $blockSlots[0];

        if ($this->dayPreference !== null && $this->dayPreference->weight > 0.0) {
            $firstDay = $daySlots[0]->start->getTimestamp();
            $lastDay = $daySlots[count($daySlots) - 1]->start->getTimestamp();
            $position = $this->position($firstSlot->start->getTimestamp(), $firstDay, $lastDay);
            $score += $this->dayPreference->weight
                * (1.0 - abs($position - $this->dayPreference->value));
        }

        if ($this->weekPreference !== null && $this->weekPreference->weight > 0.0) {
            [$firstWeek, $lastWeek] = $this->weekScaleForDate($date);
            $position = $this->position($firstSlot->start->getTimestamp(), $firstWeek, $lastWeek);
            $score += $this->weekPreference->weight
                * (1.0 - abs($position - $this->weekPreference->value));
        }

        $fillMode = $this->rules->fillMode();
        if ($fillMode === 'compact') {
            $score += 1.0 / (1.0 + $dayWindows);
        }

        $minLessons = $this->rules->minLessonsPerDayFor($date->weekday());
        if ($minLessons > 0 && $lessonsAfterCandidate < $minLessons) {
            // Цель по минимуму уроков: мягко поощряем ещё не заполненный день.
            $score += 1.0;
        }

        $profile = $this->rules->difficultyProfile();
        if ($profile->hasPreferred()) {
            for ($offset = 0; $offset < $effectiveBlockSize; $offset++) {
                $ordinal = $blockOrdinals[$offset] ?? null;
                if ($ordinal === null) {
                    continue;
                }
                $target = $profile->preferredWeight($date->weekday(), $ordinal);
                if ($target === null) {
                    continue;
                }
                // Чем ближе вес урока к целевому, тем выше вклад (0..1).
                $score += 1.0 / (1.0 + abs($blockWeights[$offset] - $target));
            }
        }

        return $score;
    }

    private function position(int $moment, int $first, int $last): float
    {
        if ($last <= $first) {
            return 0.0;
        }

        $position = ($moment - $first) / ($last - $first);

        return max(0.0, min(1.0, $position));
    }

    /**
     * @return array{0: int, 1: int} начало первого и начало последнего
     *         доступного слота календарной недели (с учётом date_from)
     */
    private function weekScaleForDate(LocalDate $date): array
    {
        $weekStart = $date->startOfWeek();
        $key = $weekStart->value;

        if (isset($this->weekScaleCache[$key])) {
            return $this->weekScaleCache[$key];
        }

        $first = null;
        $last = null;

        for ($offset = 0; $offset < 7; $offset++) {
            $day = $weekStart->addDays($offset);
            if ($day->isBefore($this->startDate)) {
                continue;
            }

            foreach ($this->slotsForDate($day) as $slot) {
                if ($day->equals($this->startDate)
                    && $slot->start->getTimestamp() < $this->dateFrom->getTimestamp()
                ) {
                    continue;
                }

                $moment = $slot->start->getTimestamp();
                if ($first === null || $moment < $first) {
                    $first = $moment;
                }
                if ($last === null || $moment > $last) {
                    $last = $moment;
                }
            }
        }

        return $this->weekScaleCache[$key] = [$first ?? 0, $last ?? 0];
    }

    /**
     * Уроки дня домена (без учёта правил плана и занятости) и их 1-based
     * порядковые номера. По этой сетке считается «третий урок» для
     * weeklyRhythm: план может быть ограничен более узкими окнами, но
     * нумерация уроков дня от этого не сдвигается.
     *
     * @return array<int, int> timestamp начала слота => номер урока дня
     */
    private function domainSlotOrdinalsForDate(LocalDate $date): array
    {
        $key = $date->value;

        if (array_key_exists($key, $this->domainSlotOrdinalsCache)) {
            return $this->domainSlotOrdinalsCache[$key];
        }

        $slots = $this->schedulePlanner->slotsFor(
            date: $date,
            timezone: $this->timezone,
            rules: $this->rules->withoutSubjects(),
            planRules: PlanRules::none(),
            object: $this->object,
            occupied: [],
            cycleAnchor: $this->startDate,
        )->slots();

        $ordinals = [];
        foreach ($slots as $index => $slot) {
            $ordinals[$slot->start->getTimestamp()] = $index + 1;
        }

        return $this->domainSlotOrdinalsCache[$key] = $ordinals;
    }

    /**
     * Свободные слоты дня без учёта границ конкретного отрезка ручных
     * постановок. Кэш общий для плана; границы применяются после кэша.
     *
     * @return list<TimeInterval>
     */
    private function slotsForDate(
        LocalDate $date,
        ?DateTimeImmutable $notBefore = null,
        ?DateTimeImmutable $notAfter = null,
    ): array {
        $key = $date->value;

        if (!array_key_exists($key, $this->daySlotsCache)) {
            $this->daySlotsCache[$key] = $this->schedulePlanner->slotsFor(
                date: $date,
                timezone: $this->timezone,
                rules: $this->rules,
                planRules: $this->planRules,
                object: $this->object,
                occupied: $this->occupied,
                cycleAnchor: $this->startDate,
            )->slots();
        }

        $slots = $this->daySlotsCache[$key];

        if ($notBefore === null && $notAfter === null) {
            return $slots;
        }

        return array_values(array_filter(
            $slots,
            static function (TimeInterval $slot) use ($notBefore, $notAfter): bool {
                if ($notBefore !== null
                    && $slot->start->getTimestamp() < $notBefore->getTimestamp()
                ) {
                    return false;
                }

                if ($notAfter !== null
                    && $slot->end->getTimestamp() > $notAfter->getTimestamp()
                ) {
                    return false;
                }

                return true;
            },
        ));
    }
}
