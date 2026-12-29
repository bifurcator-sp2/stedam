<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\Scheduling\DTOs\ScheduleTraceCollection;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\LessonWeightPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\CycleStampGrid;
use App\Domain\Scheduling\Services\CycleStampPatcher;
use App\Domain\Scheduling\Services\ManualScheduleIntervals;
use App\Domain\Scheduling\Trace\ScheduleTrace;
use App\Domain\Scheduling\ValueObjects\CycleOverrides;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\CycleStampOperation;
use App\Domain\Scheduling\ValueObjects\LessonWeight;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\OccupiedSlot;
use App\Domain\Scheduling\ValueObjects\PeriodicityPeriod;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleDraft;
use App\Domain\Scheduling\ValueObjects\PlannedLesson;
use App\Domain\Scheduling\ValueObjects\PlannedSchedule;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Оркестрация планировщиков для домена (docs/scheduler.md §2.5.2, §2.5.3).
 *
 * Автоматические планы обрабатываются по приоритету: сначала планы с
 * weeklyRhythm (в порядке id), затем планы без него (в порядке id). Ручные
 * слоты всех планов резервируются глобально раньше автоматических. Вхождения
 * не хранятся — пересчитываются из плана, правил домена, правил плана и
 * календаря.
 */
final readonly class DomainScheduleCalculator
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private CourseCatalogPortInterface $catalog,
        private CoursePlanner $coursePlanner,
        private LessonWeightPortInterface $lessonWeights,
        private int $horizonDays = 730,
    ) {}

    /**
     * Рассчитать date_to/вхождения ещё не сохранённого плана.
     *
     * Ритмичный новый план получает приоритет над автоматическими уроками
     * неритмичных существующих планов и планируется после существующих
     * ритмичных. Неритмичный новый план планируется после всех существующих.
     * Ручные постановки всех планов резервируются заранее и имеют наивысший
     * приоритет. Ответственные за сохранение изменений существующих планов —
     * вызывающие действия.
     */
    public function planCandidate(LearnDomain $domain, PlaneScheduleDraft $draft): PlannedSchedule
    {
        $domainId = $this->domainId($domain);
        $rule = $domain->rules();
        $existingPlans = $this->plans->listActiveByDomain($domainId);

        if ($rule->periodical()->enabled) {
            return $this->planPeriodicCandidate($domain, $rule, $existingPlans, $draft);
        }

        /** @var array<string, array{object: PlanObject, rules: PlanRules}> $sources */
        $sources = [];
        foreach ($existingPlans as $existing) {
            $id = $existing->id()
                ?? throw new LogicException('Active plane schedule must have an id');

            $sources[(string) $id->value] = [
                'object' => $existing->object(),
                'rules' => $existing->rules(),
            ];
        }

        $candidateKey = 'candidate';
        $sources[$candidateKey] = [
            'object' => $draft->object,
            'rules' => $draft->rules,
        ];

        $manual = $this->collectManualSchedules($sources);
        $occupied = $manual['intervals'];

        $rhythmicExisting = [];
        $regularExisting = [];
        foreach ($existingPlans as $existing) {
            if ($existing->rules()->hasWeeklyRhythm()) {
                $rhythmicExisting[] = $existing;
            } else {
                $regularExisting[] = $existing;
            }
        }

        // Ритмичный кандидат стоит выше неритмичных существующих планов.
        // Неритмичный кандидат, как и раньше, идёт последним.
        $toSchedule = $draft->rules->hasWeeklyRhythm()
            ? $rhythmicExisting
            : array_merge($rhythmicExisting, $regularExisting);

        foreach ($toSchedule as $existing) {
            $id = $existing->id()
                ?? throw new LogicException('Active plane schedule must have an id');
            $manualStarts = $manual['bySource'][(string) $id->value] ?? [];

            $planned = $this->scheduleExisting(
                $domain,
                $rule,
                $existing,
                $occupied,
                $manualStarts,
            );
            $occupied = $this->appendOccupied($occupied, $planned, $manualStarts);
        }

        return $this->schedule(
            domain: $domain,
            rule: $rule,
            object: $draft->object,
            dateFrom: $draft->dateFrom,
            durationHours: $draft->durationHours,
            planRules: $draft->rules,
            occupied: $occupied,
            manualStarts: $manual['bySource'][$candidateKey] ?? [],
        );
    }

    /**
     * Пересчитать вхождения активных планов домена по приоритету: сначала
     * планы с weeklyRhythm (в порядке id), затем без него (в порядке id).
     *
     * $override позволяет посчитать «черновой» вариант существующего плана
     * (изменённый date_from/rules) до сохранения, сохраняя его позицию по id.
     *
     * $extraManualIntervals — ручные слоты, которые не принадлежат планам
     * этого домена (используется песочницей: ручные слоты виртуальных планов
     * должны перекрывать и автоматические вхождения фоновых планов).
     *
     * $filter ограничивает набор пересчитываемых реальных планов (нужно
     * песочнице для чередования реальных и виртуальных планов по приоритету);
     * $extraOccupied — автоматические слоты, уже занятые ранее в этом проходе.
     *
     * @param list<TimeInterval> $extraManualIntervals
     * @param ScheduleTraceCollection|null $traces если задан, по каждому плану
     *        собирается подробная трасса только для объяснения слота
     * @param (callable(PlaneSchedule): bool)|null $filter
     * @param list<OccupiedSlot> $extraOccupied
     * @return array<int, PlannedSchedule> id плана => рассчитанные вхождения
     */
    public function planAll(
        LearnDomain $domain,
        ?PlaneSchedule $override = null,
        array $extraManualIntervals = [],
        ?ScheduleTraceCollection $traces = null,
        ?callable $filter = null,
        array $extraOccupied = [],
    ): array {
        $domainId = $this->domainId($domain);
        $rule = $domain->rules();

        if ($rule->periodical()->enabled
            && $filter === null
            && $extraManualIntervals === []
            && $extraOccupied === []
            && $traces === null
        ) {
            return $this->planPeriodicDomain($domain, $rule, $override);
        }

        /** @var list<array{id: int, plan: PlaneSchedule}> $effectivePlans */
        $effectivePlans = [];
        /** @var array<string, array{object: PlanObject, rules: PlanRules}> $sources */
        $sources = [];

        foreach ($this->plans->listActiveByDomain($domainId) as $existing) {
            $id = $existing->id()
                ?? throw new LogicException('Active plane schedule must have an id');

            $plan = $existing;

            if ($override !== null
                && $override->id() !== null
                && $override->id()->equals($id)
            ) {
                $plan = $override;
            }

            $effectivePlans[] = ['id' => $id->value, 'plan' => $plan];
            $sources[(string) $id->value] = [
                'object' => $plan->object(),
                'rules' => $plan->rules(),
            ];
        }

        $manual = $this->collectManualSchedules($sources, $extraManualIntervals);
        $occupied = array_merge($manual['intervals'], $extraOccupied);
        $result = [];

        $rhythmicPlans = [];
        $regularPlans = [];
        foreach ($effectivePlans as $entry) {
            if ($filter !== null && !$filter($entry['plan'])) {
                continue;
            }

            if ($entry['plan']->rules()->hasWeeklyRhythm()) {
                $rhythmicPlans[] = $entry;
            } else {
                $regularPlans[] = $entry;
            }
        }

        foreach (array_merge($rhythmicPlans, $regularPlans) as $entry) {
            $planId = $entry['id'];
            $manualStarts = $manual['bySource'][(string) $planId] ?? [];

            $trace = $traces !== null ? new ScheduleTrace() : null;

            $planned = $this->scheduleExisting(
                $domain,
                $rule,
                $entry['plan'],
                $occupied,
                $manualStarts,
                $trace,
            );

            if ($trace !== null) {
                $traces->addBackground($planId, $trace);
            }

            $result[$planId] = $planned;
            $occupied = $this->appendOccupied($occupied, $planned, $manualStarts);
        }

        // Возвращаем в порядке id, как и раньше; порядок расчёта был
        // приоритетным и на сохранённый результат не влияет.
        $ordered = [];
        foreach ($effectivePlans as $entry) {
            if (isset($result[$entry['id']])) {
                $ordered[$entry['id']] = $result[$entry['id']];
            }
        }

        return $ordered;
    }

    /**
     * Пересчитать вхождения конкретного активного плана домена в порядке
     * приоритета (нужно для записи ученика/догона, docs/scheduler.md §2.3.3).
     */
    public function planForPlan(LearnDomain $domain, PlaneSchedule $plan): PlannedSchedule
    {
        $targetId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');

        $schedules = $this->planAll($domain);

        return $schedules[$targetId->value]
            ?? throw InvalidPlan::planNotFound($targetId->value);
    }


    private function planPeriodicDomain(
        LearnDomain $domain,
        ScheduleRules $rule,
        ?PlaneSchedule $override,
    ): array {
        $domainId = $this->domainId($domain);
        $rhythmic = [];
        $regular = [];
        $ids = [];

        foreach ($this->plans->listActiveByDomain($domainId) as $existing) {
            $id = $existing->id()
                ?? throw new LogicException('Active plane schedule must have an id');
            $plan = $existing;

            if ($override !== null
                && $override->id() !== null
                && $override->id()->equals($id)
            ) {
                $plan = $override;
            }

            $descriptor = [
                'key' => (string) $id->value,
                'object' => $plan->object(),
                'dateFrom' => $plan->dateFrom(),
                'rules' => $plan->rules(),
            ];

            if ($plan->rules()->hasWeeklyRhythm()) {
                $rhythmic[] = $descriptor;
            } else {
                $regular[] = $descriptor;
            }

            $ids[] = $id->value;
        }

        $planned = $this->planPeriodic(
            $domain,
            $rule,
            array_merge($rhythmic, $regular),
            applyCycleOverrides: true,
        );

        $ordered = [];
        foreach ($ids as $id) {
            $key = (string) $id;
            if (isset($planned[$key])) {
                $ordered[$id] = $planned[$key];
            }
        }

        return $ordered;
    }

    /**
     * @param list<PlaneSchedule> $existingPlans
     */
    private function planPeriodicCandidate(
        LearnDomain $domain,
        ScheduleRules $rule,
        array $existingPlans,
        PlaneScheduleDraft $draft,
    ): PlannedSchedule {
        $rhythmic = [];
        $regular = [];
        $all = [];

        foreach ($existingPlans as $existing) {
            $id = $existing->id()
                ?? throw new LogicException('Active plane schedule must have an id');
            $descriptor = [
                'key' => (string) $id->value,
                'object' => $existing->object(),
                'dateFrom' => $existing->dateFrom(),
                'rules' => $existing->rules(),
            ];
            $all[] = $descriptor;

            if ($existing->rules()->hasWeeklyRhythm()) {
                $rhythmic[] = $descriptor;
            } else {
                $regular[] = $descriptor;
            }
        }

        $candidate = [
            'key' => 'candidate',
            'object' => $draft->object,
            'dateFrom' => $draft->dateFrom,
            'rules' => $draft->rules,
        ];
        $all[] = $candidate;

        foreach ($all as $descriptor) {
            if (!$descriptor['rules']->manualSchedules()->isEmpty()) {
                throw new InvalidScheduleConstraint(
                    'Manual schedules are not supported in a periodical domain'
                );
            }
        }

        $ordered = $draft->rules->hasWeeklyRhythm()
            ? array_merge($rhythmic, [$candidate], $regular)
            : array_merge($rhythmic, $regular, [$candidate]);

        $planned = $this->planPeriodic(
            $domain,
            $rule,
            $ordered,
            stopAtKey: 'candidate',
            applyCycleOverrides: true,
        );

        return $planned['candidate']
            ?? throw new LogicException('Periodic candidate schedule was not calculated');
    }

    /**
     * Периодичное расписание: для каждого плана строится шаблон одного цикла
     * (по приоритету планов), затем шаблон повторяется нужное число циклов.
     * В последнем цикле лишние слоты шаблона остаются дырками.
     *
     * @param list<array{
     *     key: string,
     *     object: PlanObject,
     *     dateFrom: DateTimeImmutable,
     *     rules: PlanRules,
     *     lessonIds?: list<int>,
     *     lessonWeights?: list<float|null>
     * }> $descriptors
     * @param bool $applyCycleOverrides применять ли ручные правки штампа
     *        (cycleOverrides) реального домена к реальным планам.
     * @param array<string, list<CycleStampOperation>> $cycleOverridesByKey
     *        дополнительные правки по ключу дескриптора (виртуальные планы
     *        песочницы); применяются строго и не сохраняются в домен.
     * @return array<string, PlannedSchedule>
     */
    private function planPeriodic(
        LearnDomain $domain,
        ScheduleRules $rule,
        array $descriptors,
        ?string $stopAtKey = null,
        bool $applyCycleOverrides = false,
        array $cycleOverridesByKey = [],
    ): array {
        if ($descriptors === []) {
            return [];
        }

        $periodical = $rule->periodical();
        $period = $periodical->period;
        $periodLength = $periodical->periodLength;
        $timezone = $domain->timezone();
        $tz = $timezone->toDateTimeZone();

        $earliest = null;
        foreach ($descriptors as $descriptor) {
            $date = LocalDate::fromDateTime($descriptor['dateFrom'], $tz);
            if ($earliest === null || $date->isBefore($earliest)) {
                $earliest = $date;
            }
        }
        if ($earliest === null) {
            return [];
        }
        $referenceStart = $this->periodStart($earliest, $period);

        $grid = ($applyCycleOverrides || $cycleOverridesByKey !== [])
            && $period === PeriodicityPeriod::Week
            ? CycleStampGrid::fromRules($rule)
            : null;
        $patcher = new CycleStampPatcher();

        /** @var array<string, PlannedSchedule> $result */
        $result = [];

        foreach ($descriptors as $descriptor) {
            if (!$descriptor['rules']->manualSchedules()->isEmpty()) {
                throw new InvalidScheduleConstraint(
                    'Manual schedules are not supported in a periodical domain'
                );
            }

            $pattern = $this->buildPeriodicPattern(
                $domain,
                $rule,
                $descriptor,
                $period,
                $periodLength,
                $referenceStart,
            );

            /** @var list<array{interval: TimeInterval, manual: bool}> $cells */
            $cells = array_map(
                static fn (TimeInterval $slot): array => [
                    'interval' => $slot,
                    'manual' => false,
                ],
                $pattern['slots'],
            );

            $cycleEdited = false;
            $key = $descriptor['key'];
            $planOverrides = [];
            $strictOverrides = false;

            if ($applyCycleOverrides && ctype_digit($key)) {
                $planOverrides = $rule->cycleOverrides()->forPlan((int) $key);
            }

            if (isset($cycleOverridesByKey[$key])) {
                $planOverrides = array_merge($planOverrides, $cycleOverridesByKey[$key]);
                $strictOverrides = true;
            }

            if ($planOverrides !== []) {
                if ($grid === null) {
                    if ($strictOverrides) {
                        throw new InvalidScheduleConstraint(
                            'Virtual cycle overrides require a lesson_schedule grid'
                        );
                    }
                } else {
                    $cells = $patcher->apply(
                        $cells,
                        $planOverrides,
                        $grid,
                        $pattern['cycleStart'],
                        $timezone,
                        $descriptor['dateFrom'],
                        count($pattern['lessonIds']),
                        strict: $strictOverrides,
                    );
                    $cycleEdited = true;
                }
            }

            if ($cells === []) {
                throw new InvalidScheduleConstraint(
                    'Cycle overrides removed all slots of a plane schedule'
                );
            }

            $lessonIds = $pattern['lessonIds'];
            $lessonWeightValues = $pattern['lessonWeights'];
            $totalLessons = count($lessonIds);
            $occurrences = [];
            $lessonIndex = 0;
            $cycleOffset = 0;

            while ($lessonIndex < $totalLessons) {
                foreach ($cells as $cell) {
                    $interval = $this->shiftIntervalByCycles(
                        $cell['interval'],
                        $cycleOffset,
                        $period,
                        $periodLength,
                        $tz,
                    );

                    if ($interval->start->getTimestamp() < $descriptor['dateFrom']->getTimestamp()) {
                        continue;
                    }

                    $occurrences[] = new PlannedLesson(
                        $lessonIds[$lessonIndex],
                        $interval,
                        $lessonWeightValues[$lessonIndex] ?? LessonWeight::DEFAULT,
                        $cell['manual'],
                    );
                    $lessonIndex++;

                    if ($lessonIndex >= $totalLessons) {
                        break;
                    }
                }

                if ($lessonIndex < $totalLessons) {
                    $cycleOffset++;
                }
            }

            $dateTo = $occurrences[0]->interval->end;
            foreach ($occurrences as $occurrence) {
                if ($occurrence->interval->end->getTimestamp() > $dateTo->getTimestamp()) {
                    $dateTo = $occurrence->interval->end;
                }
            }

            $comments = $pattern['comments'];
            if ($cycleEdited) {
                $comments[] = 'Штамп цикла отредактирован вручную (cycleOverrides).';
            }

            $result[$descriptor['key']] = new PlannedSchedule(
                occurrences: $occurrences,
                dateTo: $dateTo,
                comments: $comments,
            );

            if ($stopAtKey !== null && $descriptor['key'] === $stopAtKey) {
                break;
            }
        }

        return $result;
    }

    /**
     * Построить эталонный шаблон одного цикла для плана: максимум уроков
     * курса, которые помещаются в цикл по правилам домена и плана.
     *
     * @param array{
     *     key: string,
     *     object: PlanObject,
     *     dateFrom: DateTimeImmutable,
     *     rules: PlanRules,
     *     lessonIds?: list<int>,
     *     lessonWeights?: list<float|null>
     * } $descriptor
     * @return array{
     *     cycleStart: LocalDate,
     *     cycleEnd: LocalDate,
     *     patternDateFrom: LocalDate,
     *     horizonDays: int,
     *     lessonIds: list<int>,
     *     lessonWeights: list<float>,
     *     slots: list<TimeInterval>,
     *     comments: list<string>
     * }
     */
    private function buildPeriodicPattern(
        LearnDomain $domain,
        ScheduleRules $rule,
        array $descriptor,
        PeriodicityPeriod $period,
        int $periodLength,
        LocalDate $referenceStart,
    ): array {
        $tz = $domain->timezone()->toDateTimeZone();
        $object = $descriptor['object'];
        $hasExplicitLessonIds = isset($descriptor['lessonIds']);

        if (!$hasExplicitLessonIds && !$object->isCourse()) {
            throw InvalidPlan::unsupportedObject($object->object);
        }

        $lessonIds = $descriptor['lessonIds']
            ?? $this->catalog->publishedScheduledLessonIds($object->objectId);
        if ($lessonIds === null) {
            throw InvalidPlan::courseNotPlannable($object->objectId);
        }
        if ($lessonIds === []) {
            throw InvalidPlan::emptyCourse($object->objectId);
        }

        $lessonWeightValues = $this->resolveWeights(
            $lessonIds,
            $descriptor['lessonWeights'] ?? null,
        );

        $planDate = LocalDate::fromDateTime($descriptor['dateFrom'], $tz);
        $cycleIndex = $this->cycleIndex(
            $planDate,
            $referenceStart,
            $period,
            $periodLength,
        );
        $cycleStart = $this->addPeriodUnits(
            $referenceStart,
            $period,
            $periodLength * $cycleIndex,
        );
        $cycleEnd = $this->addPeriodUnits($cycleStart, $period, $periodLength);
        $patternDateFrom = $cycleStart->startOfDay($tz);
        $horizonDays = max(1, $cycleStart->daysUntil($cycleEnd));

        $attempt = function (int $count) use (
            $descriptor,
            $rule,
            $domain,
            $lessonIds,
            $lessonWeightValues,
            $horizonDays,
            $object,
            $patternDateFrom,
        ): ?PlannedSchedule {
            if ($count < 1) {
                return null;
            }

            try {
                return $this->coursePlanner->plan(
                    lessonIds: array_slice($lessonIds, 0, $count),
                    dateFrom: $patternDateFrom,
                    durationHours: $count,
                    planRules: $descriptor['rules'],
                    rules: $rule,
                    object: $object,
                    timezone: $domain->timezone(),
                    occupied: [],
                    horizonDays: $horizonDays,
                    manualStarts: [],
                    lessonWeights: array_slice($lessonWeightValues, 0, $count),
                );
            } catch (InvalidPlan) {
                return null;
            }
        };

        $low = 0;
        $high = count($lessonIds);
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($attempt($mid) !== null) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        if ($low === 0) {
            throw InvalidPlan::planningHorizonExceeded($horizonDays);
        }

        $best = $attempt($low)
            ?? throw new LogicException('Periodic pattern attempt was not calculated');

        /** @var list<TimeInterval> $slots */
        $slots = array_map(
            static fn (PlannedLesson $occurrence): TimeInterval => $occurrence->interval,
            $best->occurrences(),
        );
        usort(
            $slots,
            static fn (TimeInterval $a, TimeInterval $b): int
                => $a->start->getTimestamp() <=> $b->start->getTimestamp(),
        );

        return [
            'cycleStart' => $cycleStart,
            'cycleEnd' => $cycleEnd,
            'patternDateFrom' => $patternDateFrom,
            'horizonDays' => $horizonDays,
            'lessonIds' => $lessonIds,
            'lessonWeights' => $lessonWeightValues,
            'slots' => $slots,
            'comments' => $best->comments(),
        ];
    }

    private function periodStart(LocalDate $date, PeriodicityPeriod $period): LocalDate
    {
        return match ($period) {
            PeriodicityPeriod::Week => $date->startOfWeek(),
            PeriodicityPeriod::Month => new LocalDate(substr($date->value, 0, 7) . '-01'),
            PeriodicityPeriod::Year => new LocalDate(substr($date->value, 0, 4) . '-01-01'),
        };
    }

    private function addPeriodUnits(
        LocalDate $date,
        PeriodicityPeriod $period,
        int $units,
    ): LocalDate {
        if ($period === PeriodicityPeriod::Week) {
            return $date->addDays(7 * $units);
        }

        $unit = $period === PeriodicityPeriod::Month ? 'months' : 'years';
        $moment = new DateTimeImmutable(
            $date->value . ' 00:00:00',
            new DateTimeZone('UTC'),
        );

        return new LocalDate(
            $moment->modify(($units >= 0 ? '+' : '') . $units . ' ' . $unit)->format('Y-m-d')
        );
    }

    private function cycleIndex(
        LocalDate $date,
        LocalDate $referenceStart,
        PeriodicityPeriod $period,
        int $periodLength,
    ): int {
        if ($date->isBefore($referenceStart)) {
            return 0;
        }

        $index = 0;
        $cursor = $referenceStart;

        while (true) {
            $next = $this->addPeriodUnits($cursor, $period, $periodLength);
            if ($date->isBefore($next)) {
                return $index;
            }
            $cursor = $next;
            $index++;
        }
    }

    private function shiftIntervalByCycles(
        TimeInterval $interval,
        int $cycles,
        PeriodicityPeriod $period,
        int $periodLength,
        DateTimeZone $timezone,
    ): TimeInterval {
        if ($cycles === 0) {
            return $interval;
        }

        $units = $cycles * $periodLength;

        return new TimeInterval(
            $this->shiftMoment($interval->start, $units, $period, $timezone),
            $this->shiftMoment($interval->end, $units, $period, $timezone),
        );
    }

    private function shiftMoment(
        DateTimeImmutable $moment,
        int $units,
        PeriodicityPeriod $period,
        DateTimeZone $timezone,
    ): DateTimeImmutable {
        if ($units === 0) {
            return $moment;
        }

        $originalTimezone = $moment->getTimezone();
        $local = $moment->setTimezone($timezone);

        if ($period === PeriodicityPeriod::Week) {
            $shifted = $local->modify(
                ($units >= 0 ? '+' : '') . ($units * 7) . ' days'
            );
        } elseif ($period === PeriodicityPeriod::Month) {
            $shifted = $this->addLocalMonths($local, $units, $timezone);
        } else {
            $shifted = $this->addLocalMonths($local, $units * 12, $timezone);
        }

        return $shifted->setTimezone($originalTimezone);
    }

    private function addLocalMonths(
        DateTimeImmutable $local,
        int $months,
        DateTimeZone $timezone,
    ): DateTimeImmutable {
        $year = (int) $local->format('Y');
        $month = (int) $local->format('n');
        $day = (int) $local->format('j');

        $totalMonths = $year * 12 + ($month - 1) + $months;
        $newYear = intdiv($totalMonths, 12);
        $monthRemainder = $totalMonths % 12;

        if ($monthRemainder < 0) {
            $monthRemainder += 12;
            $newYear--;
        }

        $newMonth = $monthRemainder + 1;
        $daysInMonth = (int) (new DateTimeImmutable(
            sprintf('%04d-%02d-01', $newYear, $newMonth),
            new DateTimeZone('UTC'),
        ))->format('t');
        $newDay = min($day, $daysInMonth);

        return new DateTimeImmutable(
            sprintf(
                '%04d-%02d-%02d %s',
                $newYear,
                $newMonth,
                $newDay,
                $local->format('H:i:s'),
            ),
            $timezone,
        );
    }

    /**
     * Пересчитать домен в периодичном режиме без ограничений фильтра песочницы.
     *
     * @return array<int, PlannedSchedule>
     */
    public function planPeriodicAll(LearnDomain $domain): array
    {
        $rule = $domain->rules();

        if (!$rule->periodical()->enabled) {
            return $this->planAll($domain);
        }

        return $this->planPeriodicDomain($domain, $rule, null);
    }

    /**
     * Периодический расчёт произвольных планов (нужен песочнице для
     * виртуальных курсов): шаблон цикла строится независимо для каждого
     * плана, без «наливания» в свободные слоты других планов.
     *
     * @param list<array{
     *     key: string,
     *     object: PlanObject,
     *     dateFrom: DateTimeImmutable,
     *     rules: PlanRules,
     *     lessonIds?: list<int>,
     *     lessonWeights?: list<float|null>
     * }> $descriptors
     * @return array<string, PlannedSchedule>
     */
    public function planPeriodicDescriptors(
        LearnDomain $domain,
        array $descriptors,
        array $cycleOverridesByKey = [],
    ): array {
        return $this->planPeriodic(
            $domain,
            $domain->rules(),
            $descriptors,
            cycleOverridesByKey: $cycleOverridesByKey,
        );
    }

    /**
     * Текущий набор слотов штампа плана после применения переданных правок.
     *
     * Нужен API ручных перестановок: он проверяет, что операция адресуется
     * существующему уроку/слоту, и что итоговый штамп остаётся валидным.
     * Правила и план не сохраняются; расчёт идёт по тем же шаблонам, что и
     * при отрисовке расписания.
     *
     * @return list<CycleSlot>
     */
    public function previewCycleStamp(
        LearnDomain $domain,
        PlaneSchedule $plan,
        CycleOverrides $overrides,
    ): array {
        $rule = $domain->rules();
        $periodical = $rule->periodical();

        if (!$periodical->enabled || $periodical->period !== PeriodicityPeriod::Week) {
            throw new InvalidScheduleConstraint(
                'Cycle overrides require an enabled periodical domain with a week-based cycle'
            );
        }

        $grid = CycleStampGrid::fromRules($rule);
        if ($grid === null) {
            throw new InvalidScheduleConstraint(
                'Cycle overrides require a lesson_schedule grid'
            );
        }

        $planId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');
        $domainId = $this->domainId($domain);
        $period = $periodical->period;
        $periodLength = $periodical->periodLength;
        $timezone = $domain->timezone();
        $tz = $timezone->toDateTimeZone();

        $earliest = null;
        foreach ($this->plans->listActiveByDomain($domainId) as $existing) {
            $date = LocalDate::fromDateTime($existing->dateFrom(), $tz);
            if ($earliest === null || $date->isBefore($earliest)) {
                $earliest = $date;
            }
        }
        $planDate = LocalDate::fromDateTime($plan->dateFrom(), $tz);
        if ($earliest === null || $planDate->isBefore($earliest)) {
            $earliest = $planDate;
        }

        $referenceStart = $this->periodStart($earliest, $period);

        $pattern = $this->buildPeriodicPattern(
            $domain,
            $rule,
            [
                'key' => (string) $planId->value,
                'object' => $plan->object(),
                'dateFrom' => $plan->dateFrom(),
                'rules' => $plan->rules(),
            ],
            $period,
            $periodLength,
            $referenceStart,
        );

        /** @var list<array{interval: TimeInterval, manual: bool}> $cells */
        $cells = array_map(
            static fn (TimeInterval $slot): array => [
                'interval' => $slot,
                'manual' => false,
            ],
            $pattern['slots'],
        );

        $cells = (new CycleStampPatcher())->apply(
            $cells,
            $overrides->forPlan($planId->value),
            $grid,
            $pattern['cycleStart'],
            $timezone,
            $plan->dateFrom(),
            count($pattern['lessonIds']),
            strict: true,
        );

        if ($cells === []) {
            throw new InvalidScheduleConstraint(
                'Cycle overrides removed all slots of a plane schedule'
            );
        }

        $slots = [];
        $dateFromTimestamp = $plan->dateFrom()->getTimestamp();
        foreach ($cells as $cell) {
            // Возвращаем слоты в порядке номеров уроков первого цикла:
            // ячейки до date_from в первом цикле не получают урок и в
            // видимый штамп не входят.
            if ($cell['interval']->start->getTimestamp() < $dateFromTimestamp) {
                continue;
            }

            $slot = $grid->slotForInterval(
                $cell['interval'],
                $pattern['cycleStart'],
                $timezone,
            );

            if ($slot === null) {
                throw new InvalidScheduleConstraint(
                    'Cycle override produced a slot outside the domain grid'
                );
            }

            $slots[] = $slot;
        }

        return $slots;
    }

    /**
     * @param list<OccupiedSlot> $occupied
     * @param array<int, DateTimeImmutable> $manualStarts
     */
    private function scheduleExisting(
        LearnDomain $domain,
        ScheduleRules $rule,
        PlaneSchedule $plan,
        array $occupied,
        array $manualStarts = [],
        ?ScheduleTrace $trace = null,
    ): PlannedSchedule {
        return $this->schedule(
            domain: $domain,
            rule: $rule,
            object: $plan->object(),
            dateFrom: $plan->dateFrom(),
            durationHours: $plan->duration(),
            planRules: $plan->rules(),
            occupied: $occupied,
            manualStarts: $manualStarts,
            trace: $trace,
        );
    }

    /**
     * @param list<OccupiedSlot> $occupied
     * @param array<int, DateTimeImmutable> $manualStarts
     */
    private function schedule(
        LearnDomain $domain,
        ScheduleRules $rule,
        PlanObject $object,
        DateTimeImmutable $dateFrom,
        int $durationHours,
        PlanRules $planRules,
        array $occupied,
        array $manualStarts = [],
        ?ScheduleTrace $trace = null,
    ): PlannedSchedule {
        if (!$object->isCourse()) {
            throw InvalidPlan::unsupportedObject($object->object);
        }

        $lessonIds = $this->catalog->publishedScheduledLessonIds($object->objectId);
        if ($lessonIds === null) {
            throw InvalidPlan::courseNotPlannable($object->objectId);
        }

        return $this->coursePlanner->plan(
            lessonIds: $lessonIds,
            dateFrom: $dateFrom,
            durationHours: $durationHours,
            planRules: $planRules,
            rules: $rule,
            object: $object,
            timezone: $domain->timezone(),
            occupied: $occupied,
            horizonDays: $this->horizonDays,
            manualStarts: $manualStarts,
            trace: $trace,
            lessonWeights: $this->resolveWeights($lessonIds),
        );
    }

    /**
     * @param list<int> $lessonIds
     * @param list<float|null>|null $provided
     * @return list<float>
     */
    private function resolveWeights(array $lessonIds, ?array $provided = null): array
    {
        if ($provided !== null) {
            $result = [];
            foreach (array_values($lessonIds) as $index => $_) {
                $result[] = LessonWeight::resolve($provided[$index] ?? null);
            }

            return $result;
        }

        $raw = $this->lessonWeights->weightsFor($lessonIds);
        $result = [];
        foreach ($lessonIds as $lessonId) {
            $result[] = LessonWeight::resolve($raw[$lessonId] ?? null);
        }

        return $result;
    }

    /**
     * Ручные постановки всех планов + дополнительные ручные слоты.
     *
     * @param array<string, array{object: PlanObject, rules: PlanRules}> $sources
     * @param list<TimeInterval> $extraManualIntervals
     * @return array{
     *     intervals: list<OccupiedSlot>,
     *     bySource: array<string, array<int, DateTimeImmutable>>
     * }
     */
    private function collectManualSchedules(
        array $sources,
        array $extraManualIntervals = [],
    ): array {
        $bySource = [];
        $intervals = [];
        $occupiedSlots = [];

        foreach ($extraManualIntervals as $interval) {
            $intervals[] = $interval;
            $occupiedSlots[] = new OccupiedSlot($interval, LessonWeight::DEFAULT);
        }

        foreach ($sources as $key => $source) {
            $manualStarts = $source['rules']
                ->manualSchedules()
                ->entriesForCourse((string) $source['object']->objectId);

            $bySource[$key] = $manualStarts;
            if ($manualStarts === []) {
                continue;
            }

            $weights = [];
            if ($source['object']->isCourse()) {
                $lessonIds = $this->catalog->publishedScheduledLessonIds($source['object']->objectId);
                if ($lessonIds !== null && $lessonIds !== []) {
                    $weights = $this->resolveWeights($lessonIds);
                }
            }

            foreach ($manualStarts as $lessonNumber => $start) {
                $interval = ManualScheduleIntervals::forStart($start);
                $intervals[] = $interval;
                $occupiedSlots[] = new OccupiedSlot(
                    $interval,
                    $weights[$lessonNumber - 1] ?? LessonWeight::DEFAULT,
                );
            }
        }

        ManualScheduleIntervals::assertNoOverlaps($intervals);

        return [
            'intervals' => $occupiedSlots,
            'bySource' => $bySource,
        ];
    }

    private function domainId(LearnDomain $domain): LearnDomainId
    {
        return $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');
    }

    /**
     * @param list<OccupiedSlot> $occupied
     * @param array<int, DateTimeImmutable> $manualStarts
     * @return list<OccupiedSlot>
     */
    private function appendOccupied(
        array $occupied,
        PlannedSchedule $planned,
        array $manualStarts = [],
    ): array {
        $manualStartTimestamps = [];
        foreach ($manualStarts as $start) {
            $manualStartTimestamps[$start->getTimestamp()] = true;
        }

        foreach ($planned->occurrences() as $occurrence) {
            /** @var PlannedLesson $occurrence */
            if (isset($manualStartTimestamps[$occurrence->interval->start->getTimestamp()])) {
                // Ручной слот уже добавлен в общий список до расчёта.
                continue;
            }

            $occupied[] = new OccupiedSlot($occurrence->interval, $occurrence->weight);
        }

        return $occupied;
    }
}
