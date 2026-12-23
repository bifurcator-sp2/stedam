<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\ScheduleMatrix;
use App\Application\Scheduling\DTOs\ScheduleMatrixDay;
use App\Application\Scheduling\DTOs\ScheduleMatrixDomain;
use App\Application\Scheduling\DTOs\ScheduleMatrixEntry;
use App\Application\Scheduling\DTOs\ScheduleMatrixSlot;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Scheduling\Support\ScheduleSlotConflict;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlannedLesson;

/**
 * Проекция «домены × слоты» на период (docs/scheduler.md §2.5.2, §2.6, S8).
 *
 * Для каждого домена возвращает его локальные дни и слоты с вхождениями
 * уроков и активными учениками плана. Даты диапазона трактуются как
 * локальные даты каждого домена.
 */
final readonly class GetScheduleMatrixQuery
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private DomainScheduleCalculator $calculator,
        private int $maxDays = 366,
    ) {}

    /**
     * @param list<LearnDomainId> $domainIds
     */
    public function execute(array $domainIds, LocalDate $from, LocalDate $to): ScheduleMatrix
    {
        if ($from->isAfter($to)) {
            throw new InvalidScheduleConstraint('Matrix date_from must not be after date_to');
        }

        $days = [];
        for ($day = $from; !$day->isAfter($to); $day = $day->addDays(1)) {
            $days[] = $day;

            if (count($days) > $this->maxDays) {
                throw new InvalidScheduleConstraint(
                    'Matrix period exceeds maximum of ' . $this->maxDays . ' days',
                );
            }
        }

        $domainRows = [];

        foreach ($domainIds as $domainId) {
            $domain = $this->domains->findById($domainId)
                ?? throw LearnDomainNotFound::withId($domainId->value);
            $timezone = $domain->timezone()->toDateTimeZone();
            $plans = $this->plans->listActiveByDomain($domainId);
            $schedules = $this->calculator->planAll($domain);

            /** @var array<int, list<int>> $studentsByPlan */
            $studentsByPlan = [];
            foreach ($plans as $plan) {
                $planId = $plan->id();
                if ($planId === null) {
                    continue;
                }
                $studentsByPlan[$planId->value] = array_map(
                    static fn ($enrollment): int => $enrollment->userId()->value,
                    $this->enrollments->listActiveByPlan($planId),
                );
            }

            /** @var array<string, list<array{planId: int, lesson: PlannedLesson, lessonNumber: int, plan: \App\Domain\Scheduling\Entities\PlaneSchedule}>> $byDate */
            $byDate = [];

            foreach ($plans as $plan) {
                $planId = $plan->id();
                if ($planId === null) {
                    continue;
                }
                $planned = $schedules[$planId->value] ?? null;
                if ($planned === null) {
                    continue;
                }

                foreach ($planned->occurrences() as $lessonIndex => $occurrence) {
                    $local = $occurrence->interval->start->setTimezone($timezone);
                    $byDate[$local->format('Y-m-d')][] = [
                        'planId' => $planId->value,
                        'lesson' => $occurrence,
                        'lessonNumber' => $lessonIndex + 1,
                        'plan' => $plan,
                    ];
                }
            }

            $matrixDays = [];

            foreach ($days as $day) {
                $dayEntries = $byDate[$day->value] ?? [];

                /** @var array<string, list<array{planId: int, lesson: PlannedLesson, lessonNumber: int, plan: \App\Domain\Scheduling\Entities\PlaneSchedule}>> $bySlot */
                $bySlot = [];
                foreach ($dayEntries as $entry) {
                    $localStart = $entry['lesson']->interval->start->setTimezone($timezone);
                    $bySlot[$localStart->format('H:i')][] = $entry;
                }

                $slots = [];

                foreach ($bySlot as $entries) {
                    usort(
                        $entries,
                        static fn (array $a, array $b): int =>
                            $a['planId'] <=> $b['planId']
                            ?: $a['lesson']->lessonId <=> $b['lesson']->lessonId,
                    );

                    /** @var PlannedLesson $firstLesson */
                    $firstLesson = $entries[0]['lesson'];
                    $start = $firstLesson->interval->start;
                    $end = $firstLesson->interval->end;

                    $matrixEntries = [];
                    $labels = [];
                    foreach ($entries as $entry) {
                        $plan = $entry['plan'];
                        $matrixEntries[] = new ScheduleMatrixEntry(
                            planeScheduleId: $entry['planId'],
                            lessonId: $entry['lesson']->lessonId,
                            object: $plan->object()->object,
                            objectId: $plan->object()->objectId,
                            studentIds: $studentsByPlan[$entry['planId']] ?? [],
                        );
                        $labels[] = sprintf(
                            'курс #%d — урок %d',
                            $plan->object()->objectId,
                            $entry['lessonNumber'],
                        );
                    }

                    $slots[] = new ScheduleMatrixSlot(
                        startLocal: $start->setTimezone($timezone)->format('H:i'),
                        endLocal: $end->setTimezone($timezone)->format('H:i'),
                        start: $start,
                        end: $end,
                        entries: $matrixEntries,
                        conflict: ScheduleSlotConflict::describe($labels),
                    );
                }

                usort(
                    $slots,
                    static fn (ScheduleMatrixSlot $a, ScheduleMatrixSlot $b): int =>
                        $a->start->getTimestamp() <=> $b->start->getTimestamp(),
                );

                $matrixDays[] = new ScheduleMatrixDay($day, $slots);
            }

            $domainRows[] = new ScheduleMatrixDomain(
                id: $domainId->value,
                title: $domain->title()->value,
                type: $domain->type()->value,
                timezone: $domain->timezone()->value,
                days: $matrixDays,
            );
        }

        return new ScheduleMatrix($from, $to, $domainRows);
    }
}
