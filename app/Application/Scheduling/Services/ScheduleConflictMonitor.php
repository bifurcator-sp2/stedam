<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Actions\DetectScheduleConflictsAction;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Enums\ScheduleConflictResource;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;
use LogicException;

/**
 * Фиксирует новые пересечения и уведомляет участников
 * (docs/scheduler.md §2.5.5).
 *
 * История предупреждений не хранится: действие снимает «снимок» конфликтов
 * до изменения, затем после изменения отправляет уведомления только по
 * появившимся. Сравнение идёт по сигнатуре ресурса и пары вхождений.
 *
 * Вхождения всех участников считаются один раз на capture: каждый домен
 * пересчитывается не более одного раза, затем из общих вхождений собираются
 * domain/student/teacher/user-конфликты.
 */
final readonly class ScheduleConflictMonitor
{
    public function __construct(
        private DetectScheduleConflictsAction $detect,
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private ScheduleNotifier $notifier,
    ) {}

    /**
     * @return array<string, ScheduleConflict> сигнатура => конфликт
     */
    public function capture(LearnDomain $domain): array
    {
        $domainId = $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');

        /** @var array<int, PlaneSchedule> $domainPlans */
        $domainPlans = [];

        foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
            $planId = $plan->id()?->value;
            if ($planId !== null) {
                $domainPlans[$planId] = $plan;
            }
        }

        $studentIds = [];
        $teacherIds = [];
        $userIds = [];

        foreach ($domainPlans as $plan) {
            $teacherId = $plan->teacherId()?->value;
            if ($teacherId !== null) {
                $teacherIds[$teacherId] = $teacherId;
                $userIds[$teacherId] = $teacherId;
            }

            $planId = $plan->id();
            if ($planId === null) {
                continue;
            }

            foreach ($this->enrollments->listActiveByPlan($planId) as $enrollment) {
                $studentId = $enrollment->userId()->value;
                $studentIds[$studentId] = $studentId;
                $userIds[$studentId] = $studentId;
            }
        }

        if ($domain->isTeacherGroup()) {
            $ownerId = $domain->userId()->value;
            $teacherIds[$ownerId] = $ownerId;
            $userIds[$ownerId] = $ownerId;
        } elseif ($domain->isPersonal()) {
            // Владелец personal-домена всегда имеет отношение ко всем его
            // планам, даже если запись на конкретный план отсутствует.
            $ownerId = $domain->userId()->value;
            $userIds[$ownerId] = $ownerId;
        }

        $allPlans = $domainPlans;

        /** @var array<int, array<int, PlaneSchedule>> $studentPlans */
        $studentPlans = [];
        foreach ($studentIds as $studentId) {
            $plans = $this->detect->plansForStudent(new UserId($studentId));
            $studentPlans[$studentId] = $plans;
            $allPlans += $plans;
        }

        /** @var array<int, array<int, PlaneSchedule>> $teacherPlans */
        $teacherPlans = [];
        foreach ($teacherIds as $teacherId) {
            $plans = $this->detect->plansForTeacher(new UserId($teacherId));
            $teacherPlans[$teacherId] = $plans;
            $allPlans += $plans;
        }

        /** @var array<int, array<int, PlaneSchedule>> $userPlans */
        $userPlans = [];
        foreach ($userIds as $userId) {
            $plans = $this->detect->plansForUser(new UserId($userId));
            $userPlans[$userId] = $plans;
            $allPlans += $plans;
        }

        // Пересчитываем каждый домен один раз на весь capture. Раньше каждый
        // источник (ученик/преподаватель/пользователь) запускал план домена
        // заново, поэтому одна и та же работа повторялась десятки раз.
        $occurrences = $this->detect->occurrencesForPlans($allPlans);

        $conflicts = [];
        $seenPairs = [];

        $this->mergeConflicts(
            $conflicts,
            $seenPairs,
            $this->detect->detectOccurrences(
                ScheduleConflictResource::Domain,
                $domainId->value,
                $this->occurrencesFor($domainPlans, $occurrences),
            ),
            skipSeenPairs: false,
        );

        foreach ($studentPlans as $studentId => $plans) {
            $this->mergeConflicts(
                $conflicts,
                $seenPairs,
                $this->detect->detectOccurrences(
                    ScheduleConflictResource::Student,
                    $studentId,
                    $this->occurrencesFor($plans, $occurrences),
                ),
                skipSeenPairs: false,
            );
        }

        foreach ($teacherPlans as $teacherId => $plans) {
            $this->mergeConflicts(
                $conflicts,
                $seenPairs,
                $this->detect->detectOccurrences(
                    ScheduleConflictResource::Teacher,
                    $teacherId,
                    $this->occurrencesFor($plans, $occurrences),
                ),
                skipSeenPairs: false,
            );
        }

        foreach ($userPlans as $userId => $plans) {
            $this->mergeConflicts(
                $conflicts,
                $seenPairs,
                $this->detect->detectOccurrences(
                    ScheduleConflictResource::User,
                    $userId,
                    $this->occurrencesFor($plans, $occurrences),
                ),
                // Пересечение внутри одной роли уже представлено источником
                // student/teacher/domain — не дублируем его как user.
                skipSeenPairs: true,
            );
        }

        return $conflicts;
    }

    /**
     * @param array<string, ScheduleConflict> $conflicts
     * @param array<string, true> $seenPairs
     * @param list<ScheduleConflict> $found
     */
    private function mergeConflicts(
        array &$conflicts,
        array &$seenPairs,
        array $found,
        bool $skipSeenPairs,
    ): void {
        foreach ($found as $conflict) {
            $pair = $this->pairSignature($conflict);

            if ($skipSeenPairs && isset($seenPairs[$pair])) {
                continue;
            }

            $conflicts[$this->signature($conflict)] = $conflict;
            $seenPairs[$pair] = true;
        }
    }

    /**
     * @param array<int, PlaneSchedule> $plans
     * @param array<int, list<ScheduleOccurrence>> $occurrencesByPlan
     * @return list<ScheduleOccurrence>
     */
    private function occurrencesFor(array $plans, array $occurrencesByPlan): array
    {
        $result = [];

        foreach ($plans as $plan) {
            $planId = $plan->id()?->value;
            if ($planId === null) {
                continue;
            }

            foreach ($occurrencesByPlan[$planId] ?? [] as $occurrence) {
                $result[] = $occurrence;
            }
        }

        return $result;
    }

    /**
     * @param array<string, ScheduleConflict> $before
     */
    public function notifyNew(LearnDomain $domain, array $before): void
    {
        $after = $this->capture($domain);

        foreach (array_diff_key($after, $before) as $conflict) {
            $this->notifyConflict($conflict);
        }
    }

    private function notifyConflict(ScheduleConflict $conflict): void
    {
        /** @var array<int, int> $recipients */
        $recipients = [];

        $addRecipient = static function (int $userId) use (&$recipients): void {
            $recipients[$userId] = $userId;
        };

        if ($conflict->resource === ScheduleConflictResource::Student
            || $conflict->resource === ScheduleConflictResource::User
        ) {
            $addRecipient($conflict->resourceId);
            foreach ($this->access->parentIdsOf($conflict->resourceId) as $parentId) {
                $addRecipient($parentId);
            }
        } elseif ($conflict->resource === ScheduleConflictResource::Teacher) {
            $addRecipient($conflict->resourceId);
        }

        $planIds = [
            $conflict->first->planeScheduleId,
            $conflict->second->planeScheduleId,
        ];

        foreach (array_unique($planIds) as $planId) {
            $plan = $this->plans->findById(new PlaneScheduleId($planId));
            if ($plan === null) {
                continue;
            }

            $id = $plan->id();
            if ($id === null) {
                continue;
            }

            foreach ($this->enrollments->listActiveByPlan($id) as $enrollment) {
                $studentId = $enrollment->userId()->value;
                $addRecipient($studentId);
                foreach ($this->access->parentIdsOf($studentId) as $parentId) {
                    $addRecipient($parentId);
                }
            }

            $teacherId = $plan->teacherId()?->value;
            if ($teacherId !== null) {
                $addRecipient($teacherId);
            }

            $domain = $this->domains->findById($plan->learnDomainId());
            if ($domain !== null) {
                $addRecipient($domain->userId()->value);
            }
        }

        if ($recipients === []) {
            return;
        }

        $this->notifier->notifyConflicts(
            array_values($recipients),
            [$conflict->toArray()],
        );
    }

    private function signature(ScheduleConflict $conflict): string
    {
        return implode(':', [
            $conflict->resource->value,
            $conflict->resourceId,
            $this->pairSignature($conflict),
            $conflict->overlap->start->getTimestamp(),
            $conflict->overlap->end->getTimestamp(),
        ]);
    }

    /**
     * Сигнатура пары вхождений без ресурса и интервала пересечения:
     * позволяет не дублировать одно и то же пересечение как user и как
     * student/teacher/domain.
     */
    private function pairSignature(ScheduleConflict $conflict): string
    {
        return implode(':', [
            $conflict->first->planeScheduleId,
            $conflict->first->lessonId,
            $conflict->first->interval->start->getTimestamp(),
            $conflict->first->interval->end->getTimestamp(),
            $conflict->second->planeScheduleId,
            $conflict->second->lessonId,
            $conflict->second->interval->start->getTimestamp(),
            $conflict->second->interval->end->getTimestamp(),
        ]);
    }
}
