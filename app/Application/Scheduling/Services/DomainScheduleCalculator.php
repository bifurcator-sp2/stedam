<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\Scheduling\DTOs\ScheduleTraceCollection;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\ManualScheduleIntervals;
use App\Domain\Scheduling\Trace\ScheduleTrace;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleDraft;
use App\Domain\Scheduling\ValueObjects\PlannedLesson;
use App\Domain\Scheduling\ValueObjects\PlannedSchedule;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use DateTimeImmutable;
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
     * @param list<TimeInterval> $extraOccupied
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

    /**
     * @param list<TimeInterval> $occupied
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
     * @param list<TimeInterval> $occupied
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

        $lessonIds = $this->catalog->publishedLessonIds($object->objectId);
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
        );
    }

    /**
     * Ручные постановки всех планов + дополнительные ручные слоты.
     *
     * @param array<string, array{object: PlanObject, rules: PlanRules}> $sources
     * @param list<TimeInterval> $extraManualIntervals
     * @return array{
     *     intervals: list<TimeInterval>,
     *     bySource: array<string, array<int, DateTimeImmutable>>
     * }
     */
    private function collectManualSchedules(
        array $sources,
        array $extraManualIntervals = [],
    ): array {
        $bySource = [];
        $intervals = $extraManualIntervals;

        foreach ($sources as $key => $source) {
            $manualStarts = $source['rules']
                ->manualSchedules()
                ->entriesForCourse((string) $source['object']->objectId);

            $bySource[$key] = $manualStarts;

            foreach ($manualStarts as $start) {
                $intervals[] = ManualScheduleIntervals::forStart($start);
            }
        }

        ManualScheduleIntervals::assertNoOverlaps($intervals);

        return [
            'intervals' => $intervals,
            'bySource' => $bySource,
        ];
    }

    private function domainId(LearnDomain $domain): LearnDomainId
    {
        return $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');
    }

    /**
     * @param list<TimeInterval> $occupied
     * @param array<int, DateTimeImmutable> $manualStarts
     * @return list<TimeInterval>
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

            $occupied[] = $occurrence->interval;
        }

        return $occupied;
    }
}
