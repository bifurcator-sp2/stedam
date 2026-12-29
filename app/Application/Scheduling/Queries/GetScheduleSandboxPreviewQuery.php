<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\Scheduling\DTOs\SandboxCycleOverrides;
use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\DTOs\ScheduleSandboxDay;
use App\Application\Scheduling\DTOs\ScheduleSandboxEntry;
use App\Application\Scheduling\DTOs\ScheduleSandboxPlan;
use App\Application\Scheduling\DTOs\ScheduleSandboxPreview;
use App\Application\Scheduling\DTOs\ScheduleSandboxSlot;
use App\Application\Scheduling\DTOs\ScheduleTraceCollection;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\LessonWeightPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Scheduling\Support\HolidayNameResolver;
use App\Application\Scheduling\Support\ScheduleSlotConflict;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\ManualScheduleIntervals;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\Trace\ScheduleTrace;
use App\Domain\Scheduling\ValueObjects\LessonWeight;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\OccupiedSlot;
use App\Domain\Scheduling\ValueObjects\PeriodicityPeriod;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Песочница расписания: сухой прогон поверх текущего домена
 * (docs/scheduler-api-spec.md §4.4).
 *
 * Планы рассчитываются по приоритету: сначала ритмичные (weeklyRhythm), затем
 * неритмичные; внутри группы — реальные в порядке id, затем виртуальные в
 * переданном порядке. Ручные слоты всех планов резервируются глобально.
 * Ничего не сохраняется: используются только read-порты, планировщики и
 * каталог курсов.
 */
final readonly class GetScheduleSandboxPreviewQuery
{
    public const VIRTUAL_OBJECT = 'sandbox.course';

    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private CourseCatalogPortInterface $catalog,
        private DomainScheduleCalculator $calculator,
        private CoursePlanner $coursePlanner,
        private SchedulePlanner $schedulePlanner,
        private int $horizonDays = 730,
        private int $maxDays = 366,
        private ?HolidayNameResolver $holidayNames = null,
        private ?LessonWeightPortInterface $lessonWeights = null,
    ) {}

    /**
     * @param list<SandboxVirtualPlan> $virtualPlans
     * @param ScheduleTraceCollection|null $traces если задан, по каждому
     *        реальному и виртуальному плану собирается подробная трасса
     * @param SandboxCycleOverrides|null $virtualCycleOverrides ручные правки
     *        штампа виртуальных планов (plan_key); живут только в запросе
     */
    public function execute(
        LearnDomain $domain,
        LocalDate $dateFrom,
        LocalDate $dateTo,
        array $virtualPlans,
        ?ScheduleTraceCollection $traces = null,
        ?SandboxCycleOverrides $virtualCycleOverrides = null,
    ): ScheduleSandboxPreview {
        if ($dateFrom->isAfter($dateTo)) {
            throw new InvalidScheduleConstraint('Sandbox date_from must not be after date_to');
        }

        $virtualCycleOverrides ??= SandboxCycleOverrides::empty();

        $days = $this->viewDays($dateFrom, $dateTo);
        $timezone = $domain->timezone();
        $tz = $timezone->toDateTimeZone();
        $domainRules = $domain->rules();
        $virtualRules = $domainRules->withoutSubjects();

        if (!$virtualCycleOverrides->isEmpty()
            && (!$domainRules->periodical()->enabled
                || $domainRules->periodical()->period !== PeriodicityPeriod::Week)
        ) {
            throw new InvalidScheduleConstraint(
                'Virtual cycle overrides require an enabled periodical week-based domain'
            );
        }

        $domainId = $domain->id()
            ?? throw new LogicException('Sandbox requires a saved learn domain');

        /** @var array<string, array<int, DateTimeImmutable>> $virtualManualStarts */
        $virtualManualStarts = [];
        /** @var list<TimeInterval> $virtualManualIntervals */
        $virtualManualIntervals = [];
        /** @var list<OccupiedSlot> $virtualManualSlots */
        $virtualManualSlots = [];

        foreach ($virtualPlans as $virtualPlan) {
            $manualStarts = $virtualPlan->rules
                ->manualSchedules()
                ->entriesForCourse($virtualPlan->key);

            $virtualManualStarts[$virtualPlan->key] = $manualStarts;

            foreach ($manualStarts as $start) {
                $interval = ManualScheduleIntervals::forStart($start);
                $virtualManualIntervals[] = $interval;
                $virtualManualSlots[] = new OccupiedSlot($interval, LessonWeight::DEFAULT);
            }
        }

        $realPlans = $this->plans->listActiveByDomain($domainId);

        /** @var list<OccupiedSlot> $allManualSlots */
        $allManualSlots = $virtualManualSlots;

        /** @var array<int, array<int, int>> $realManualLessonByStartTime */
        $realManualLessonByStartTime = [];
        foreach ($realPlans as $plan) {
            $planId = $plan->id()
                ?? throw new LogicException('Active plane schedule must have an id');
            $object = $plan->object();
            $manualByStartTime = [];

            $manualEntries = $plan->rules()
                ->manualSchedules()
                ->entriesForCourse((string) $object->objectId);

            $manualWeights = [];
            if ($manualEntries !== []) {
                $lessonIds = $object->isCourse()
                    ? $this->catalog->publishedScheduledLessonIds($object->objectId)
                    : null;
                if ($lessonIds !== null && $lessonIds !== [] && $this->lessonWeights !== null) {
                    $rawWeights = $this->lessonWeights->weightsFor($lessonIds);
                    $manualWeights = $rawWeights;
                } else {
                    $lessonIds = [];
                }
            } else {
                $lessonIds = [];
            }

            foreach ($manualEntries as $manualLessonNumber => $manualStart) {
                $manualByStartTime[$manualStart->getTimestamp()] = $manualLessonNumber;
                $lessonId = $lessonIds[$manualLessonNumber - 1] ?? null;
                $allManualSlots[] = new OccupiedSlot(
                    ManualScheduleIntervals::forStart($manualStart),
                    LessonWeight::resolve(
                        $lessonId !== null ? ($manualWeights[$lessonId] ?? null) : null
                    ),
                );
            }

            $realManualLessonByStartTime[$planId->value] = $manualByStartTime;
        }

        /** @var list<array{index: int, plan: SandboxVirtualPlan}> $rhythmicVirtualPlans */
        $rhythmicVirtualPlans = [];
        /** @var list<array{index: int, plan: SandboxVirtualPlan}> $regularVirtualPlans */
        $regularVirtualPlans = [];

        foreach (array_values($virtualPlans) as $virtualIndex => $virtualPlan) {
            $entry = ['index' => $virtualIndex, 'plan' => $virtualPlan];
            if ($virtualPlan->rules->hasWeeklyRhythm()) {
                $rhythmicVirtualPlans[] = $entry;
            } else {
                $regularVirtualPlans[] = $entry;
            }
        }

        /** @var list<OccupiedSlot> $autoOccupied */
        $autoOccupied = [];

        /**
         * @param list<array{index: int, plan: SandboxVirtualPlan}> $group
         * @return array<int, array{planned: mixed, error: ?string}>
         */
        $planVirtualGroup = function (array $group) use (
            &$autoOccupied,
            $allManualSlots,
            $virtualManualStarts,
            $virtualRules,
            $timezone,
            $traces,
        ): array {
            $results = [];

            foreach ($group as $entry) {
                $virtualIndex = $entry['index'];
                $virtualPlan = $entry['plan'];
                $planObject = new PlanObject(self::VIRTUAL_OBJECT, $virtualIndex + 1);
                $trace = $traces !== null ? new ScheduleTrace() : null;

                try {
                    $planned = $this->coursePlanner->plan(
                        lessonIds: range(1, $virtualPlan->lessonsCount),
                        dateFrom: $virtualPlan->dateFrom,
                        durationHours: $virtualPlan->lessonsCount,
                        planRules: $virtualPlan->rules,
                        rules: $virtualRules,
                        object: $planObject,
                        timezone: $timezone,
                        occupied: array_merge($allManualSlots, $autoOccupied),
                        horizonDays: $this->horizonDays,
                        manualStarts: $virtualManualStarts[$virtualPlan->key] ?? [],
                        trace: $trace,
                        lessonWeights: array_fill(
                            0,
                            $virtualPlan->lessonsCount,
                            LessonWeight::DEFAULT,
                        ),
                    );
                } catch (InvalidPlan $exception) {
                    // Ручные слоты этого плана уже зарезервированы глобально.
                    // Показывать остальные планы без них или частично применять
                    // ручную раскладку нельзя — это ошибка сценария.
                    if (($virtualManualStarts[$virtualPlan->key] ?? []) !== []) {
                        throw $exception;
                    }

                    $results[$virtualIndex] = [
                        'planned' => null,
                        'error' => $exception->getMessage(),
                    ];

                    continue;
                }

                if ($trace !== null) {
                    $traces->addSandbox($virtualPlan->key, $trace);
                }

                $manualStartTimestamps = [];
                foreach ($virtualManualStarts[$virtualPlan->key] ?? [] as $start) {
                    $manualStartTimestamps[$start->getTimestamp()] = true;
                }

                foreach ($planned->occurrences() as $occurrence) {
                    if (!isset($manualStartTimestamps[$occurrence->interval->start->getTimestamp()])) {
                        $autoOccupied[] = new OccupiedSlot(
                            $occurrence->interval,
                            $occurrence->weight,
                        );
                    }
                }

                $results[$virtualIndex] = [
                    'planned' => $planned,
                    'error' => null,
                ];
            }

            return $results;
        };

        if ($domainRules->periodical()->enabled) {
            // Периодичный домен: каждый план штампуется своим эталоном цикла
            // независимо от других планов. Совпавшие слоты разных курсов не
            // разводятся, а остаются в расписании и получают conflict.
            $periodicRealSchedules = $this->calculator->planPeriodicAll($domain);

            foreach ($periodicRealSchedules as $planned) {
                foreach ($planned->occurrences() as $occurrence) {
                    $autoOccupied[] = new OccupiedSlot(
                        $occurrence->interval,
                        $occurrence->weight,
                    );
                }
            }

            $virtualResults = [];
            $virtualOrder = array_merge($rhythmicVirtualPlans, $regularVirtualPlans);

            foreach ($virtualOrder as $entry) {
                $virtualIndex = $entry['index'];
                $virtualPlan = $entry['plan'];
                $planObject = new PlanObject(self::VIRTUAL_OBJECT, $virtualIndex + 1);

                $planOverrides = $virtualCycleOverrides->forPlan($virtualPlan->key);

                try {
                    $plannedByKey = $this->calculator->planPeriodicDescriptors(
                        $domain,
                        [[
                            'key' => $virtualPlan->key,
                            'object' => $planObject,
                            'dateFrom' => $virtualPlan->dateFrom,
                            'rules' => $virtualPlan->rules,
                            'lessonIds' => range(1, $virtualPlan->lessonsCount),
                            'lessonWeights' => array_fill(
                                0,
                                $virtualPlan->lessonsCount,
                                LessonWeight::DEFAULT,
                            ),
                        ]],
                        $planOverrides === [] ? [] : [$virtualPlan->key => $planOverrides],
                    );
                    $planned = $plannedByKey[$virtualPlan->key]
                        ?? throw new LogicException(
                            "Periodic virtual schedule is missing for plan {$virtualPlan->key}"
                        );
                } catch (InvalidPlan $exception) {
                    if (($virtualManualStarts[$virtualPlan->key] ?? []) !== []) {
                        throw $exception;
                    }

                    $virtualResults[$virtualIndex] = [
                        'planned' => null,
                        'error' => $exception->getMessage(),
                    ];
                    continue;
                }

                foreach ($planned->occurrences() as $occurrence) {
                    $autoOccupied[] = new OccupiedSlot(
                        $occurrence->interval,
                        $occurrence->weight,
                    );
                }

                $virtualResults[$virtualIndex] = [
                    'planned' => $planned,
                    'error' => null,
                ];
            }

            $realSchedules = $periodicRealSchedules;
        } else {
            // 1. Реальные ритмичные планы.
            $realSchedules = $this->calculator->planAll(
                $domain,
                null,
                $virtualManualIntervals,
                $traces,
                static fn ($plan): bool => $plan->rules()->hasWeeklyRhythm(),
            );
            foreach ($realSchedules as $planId => $planned) {
                $manualByStartTime = $realManualLessonByStartTime[$planId] ?? [];
                foreach ($planned->occurrences() as $occurrence) {
                    if (!isset($manualByStartTime[$occurrence->interval->start->getTimestamp()])) {
                        $autoOccupied[] = new OccupiedSlot(
                        $occurrence->interval,
                        $occurrence->weight,
                    );
                    }
                }
            }

            // 2. Виртуальные ритмичные планы — после реальных ритмичных, но до
            //    неритмичных планов любого происхождения.
            $virtualResults = $planVirtualGroup($rhythmicVirtualPlans);

            // 3. Реальные неритмичные планы уступают всем ритмичным.
            $realRegularSchedules = $this->calculator->planAll(
                $domain,
                null,
                $virtualManualIntervals,
                $traces,
                static fn ($plan): bool => !$plan->rules()->hasWeeklyRhythm(),
                $autoOccupied,
            );
            $realSchedules += $realRegularSchedules;
            foreach ($realRegularSchedules as $planId => $planned) {
                $manualByStartTime = $realManualLessonByStartTime[$planId] ?? [];
                foreach ($planned->occurrences() as $occurrence) {
                    if (!isset($manualByStartTime[$occurrence->interval->start->getTimestamp()])) {
                        $autoOccupied[] = new OccupiedSlot(
                        $occurrence->interval,
                        $occurrence->weight,
                    );
                    }
                }
            }

            // 4. Виртуальные неритмичные планы — последними.
            $virtualResults += $planVirtualGroup($regularVirtualPlans);
        }

        $occupiedForView = array_merge($allManualSlots, $autoOccupied);

        $lessonCycleAnchor = null;
        if ($domainRules->periodical()->enabled) {
            $earliest = null;
            foreach ($realPlans as $plan) {
                $planDate = LocalDate::fromDateTime($plan->dateFrom(), $tz);
                if ($earliest === null || $planDate->isBefore($earliest)) {
                    $earliest = $planDate;
                }
            }
            foreach ($virtualPlans as $virtualPlan) {
                $planDate = LocalDate::fromDateTime($virtualPlan->dateFrom, $tz);
                if ($earliest === null || $planDate->isBefore($earliest)) {
                    $earliest = $planDate;
                }
            }
            $lessonCycleAnchor = ($earliest ?? $dateFrom)->startOfWeek();
        }

        /** @var array<string, array<int, list<ScheduleSandboxEntry>>> $entriesByDate */
        $entriesByDate = [];
        /** @var list<string> $comments */
        $comments = [];
        /** @var array<string, string> $virtualPlanTitles */
        $virtualPlanTitles = [];
        foreach ($virtualPlans as $virtualPlan) {
            $virtualPlanTitles[$virtualPlan->key] = $virtualPlan->title;
        }
        /** @var array<int, TimeInterval> $intervalsByStart */
        $intervalsByStart = [];
        /** @var array<int, ?string> $courseTitles */
        $courseTitles = [];

        foreach ($realPlans as $plan) {
            $planId = $plan->id()
                ?? throw new LogicException('Active plane schedule must have an id');

            $planned = $realSchedules[$planId->value] ?? null;
            if ($planned === null) {
                throw new LogicException(
                    "Sandbox background schedule is missing for plan {$planId->value}"
                );
            }

            $object = $plan->object();
            $courseId = $object->objectId;
            $manualStartsByTimestamp = $realManualLessonByStartTime[$planId->value] ?? [];

            if (!array_key_exists($courseId, $courseTitles)) {
                $courseTitles[$courseId] = $this->catalog->course($courseId)?->title()->value;
            }

            $courseLabel = $courseTitles[$courseId] ?? "Курс #{$courseId}";

            foreach ($planned->comments() as $comment) {
                $comments[] = "{$courseLabel}: {$comment}";
            }

            foreach ($planned->occurrences() as $lessonIndex => $occurrence) {
                $this->addEntry(
                    entriesByDate: $entriesByDate,
                    intervalsByStart: $intervalsByStart,
                    interval: $occurrence->interval,
                    timezone: $tz,
                    entry: ScheduleSandboxEntry::background(
                        planeScheduleId: $planId->value,
                        object: $object->object,
                        objectId: $object->objectId,
                        courseTitle: $courseTitles[$courseId],
                        lessonId: $occurrence->lessonId,
                        lessonNumber: $lessonIndex + 1,
                        manual: $occurrence->manual
                            || ($manualStartsByTimestamp[$occurrence->interval->start->getTimestamp()] ?? null)
                                === $lessonIndex + 1,
                    ),
                );
            }
        }

        /** @var list<ScheduleSandboxPlan> $planSummaries */
        $planSummaries = [];

        foreach (array_values($virtualPlans) as $virtualIndex => $virtualPlan) {
            $result = $virtualResults[$virtualIndex] ?? null;
            if ($result === null) {
                throw new LogicException(
                    "Sandbox virtual schedule is missing for plan {$virtualPlan->key}"
                );
            }

            if ($result['planned'] === null) {
                $planSummaries[] = ScheduleSandboxPlan::failed(
                    key: $virtualPlan->key,
                    title: $virtualPlan->title,
                    lessonsCount: $virtualPlan->lessonsCount,
                    dateFrom: $virtualPlan->dateFrom,
                    message: $result['error'] ?? 'Планирование не удалось',
                );

                continue;
            }

            $planned = $result['planned'];
            $manualStartTimestampToLesson = [];
            foreach ($virtualManualStarts[$virtualPlan->key] ?? [] as $manualLesson => $start) {
                $manualStartTimestampToLesson[$start->getTimestamp()] = $manualLesson;
            }

            foreach ($planned->comments() as $comment) {
                $comments[] = "{$virtualPlan->title}: {$comment}";
            }

            foreach ($planned->occurrences() as $lessonIndex => $occurrence) {
                $this->addEntry(
                    entriesByDate: $entriesByDate,
                    intervalsByStart: $intervalsByStart,
                    interval: $occurrence->interval,
                    timezone: $tz,
                    entry: ScheduleSandboxEntry::sandbox(
                        planKey: $virtualPlan->key,
                        lessonNumber: $lessonIndex + 1,
                        manual: $occurrence->manual
                            || ($manualStartTimestampToLesson[$occurrence->interval->start->getTimestamp()] ?? null)
                                === $lessonIndex + 1,
                    ),
                );
            }

            $planSummaries[] = ScheduleSandboxPlan::ok(
                key: $virtualPlan->key,
                title: $virtualPlan->title,
                lessonsCount: $virtualPlan->lessonsCount,
                dateFrom: $virtualPlan->dateFrom,
                dateTo: $planned->dateTo(),
                scheduledLessons: count($planned->occurrences()),
            );
        }

        /** @var list<ScheduleSandboxDay> $resultDays */
        $resultDays = [];

        foreach ($days as $date) {
            /** @var array<int, array{interval: TimeInterval, entries: list<ScheduleSandboxEntry>}> $slotMap */
            $slotMap = [];

            foreach ($entriesByDate[$date->value] ?? [] as $timestamp => $entries) {
                $slotMap[$timestamp] = [
                    'interval' => $intervalsByStart[$timestamp],
                    'entries' => $entries,
                ];
            }

            $freeSlots = $this->schedulePlanner->slotsFor(
                date: $date,
                timezone: $timezone,
                rules: $virtualRules,
                planRules: PlanRules::none(),
                object: new PlanObject(self::VIRTUAL_OBJECT, 1),
                occupied: $occupiedForView,
                cycleAnchor: $lessonCycleAnchor,
            )->slots();

            foreach ($freeSlots as $freeSlot) {
                $timestamp = $freeSlot->start->getTimestamp();

                if (!isset($slotMap[$timestamp])) {
                    $slotMap[$timestamp] = [
                        'interval' => $freeSlot,
                        'entries' => [],
                    ];
                }
            }

            ksort($slotMap);

            $slots = [];
            foreach ($slotMap as $slotData) {
                $interval = $slotData['interval'];
                $entries = $slotData['entries'];

                usort(
                    $entries,
                    static fn (ScheduleSandboxEntry $a, ScheduleSandboxEntry $b): int =>
                        ($a->kind === 'background' ? 0 : 1)
                        <=> ($b->kind === 'background' ? 0 : 1),
                );

                $labels = array_map(
                    static function (ScheduleSandboxEntry $entry) use ($virtualPlanTitles): string {
                        if ($entry->kind === 'background') {
                            $title = $entry->courseTitle
                                ?? ('Курс #' . ($entry->objectId ?? '?'));
                        } else {
                            $title = $virtualPlanTitles[$entry->planKey ?? '']
                                ?? ('Курс ' . ($entry->planKey ?? '?'));
                        }

                        return $title . ' — урок ' . $entry->lessonNumber;
                    },
                    $entries,
                );

                $slots[] = new ScheduleSandboxSlot(
                    startLocal: $interval->start->setTimezone($tz)->format('H:i'),
                    endLocal: $interval->end->setTimezone($tz)->format('H:i'),
                    start: $interval->start,
                    end: $interval->end,
                    entries: $entries,
                    conflict: ScheduleSlotConflict::describe($labels),
                );
            }

            $isDomainHoliday = in_array($date->value, $domainRules->holidays(), true)
                || in_array(substr($date->value, 5), $domainRules->holidays(), true);
            $isHoliday = $isDomainHoliday;
            $holidayTitle = null;
            if ($isHoliday) {
                $holidayTitle = $this->holidayNames?->titleFor($date->value)
                    ?? $this->schedulePlanner->calendarHolidayTitle($date)
                    ?? 'Праздничный день';
            }

            $resultDays[] = new ScheduleSandboxDay(
                date: $date,
                slots: $slots,
                holiday: $isHoliday,
                holidayTitle: $holidayTitle,
            );
        }

        return new ScheduleSandboxPreview(
            learnDomainId: $domainId->value,
            timezone: $timezone->value,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            backgroundPlanCount: count($realPlans),
            comments: $comments,
            plans: $planSummaries,
            days: $resultDays,
        );
    }

    /**
     * @return list<LocalDate>
     */
    private function viewDays(LocalDate $from, LocalDate $to): array
    {
        $days = [];

        for ($day = $from; !$day->isAfter($to); $day = $day->addDays(1)) {
            $days[] = $day;

            if (count($days) > $this->maxDays) {
                throw new InvalidScheduleConstraint(
                    'Sandbox period exceeds maximum of ' . $this->maxDays . ' days'
                );
            }
        }

        return $days;
    }

    /**
     * @param array<string, array<int, list<ScheduleSandboxEntry>>> $entriesByDate
     * @param array<int, TimeInterval> $intervalsByStart
     */
    private function addEntry(
        array &$entriesByDate,
        array &$intervalsByStart,
        TimeInterval $interval,
        DateTimeZone $timezone,
        ScheduleSandboxEntry $entry,
    ): void {
        $localDate = $interval->start->setTimezone($timezone)->format('Y-m-d');
        $timestamp = $interval->start->getTimestamp();

        $entriesByDate[$localDate][$timestamp][] = $entry;
        $intervalsByStart[$timestamp] = $interval;
    }
}
