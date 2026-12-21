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
use App\Domain\Scheduling\Enums\ScheduleConflictResource;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use LogicException;

/**
 * Фиксирует новые пересечения и уведомляет участников
 * (docs/scheduler.md §2.5.5).
 *
 * История предупреждений не хранится: действие снимает «снимок» конфликтов
 * до изменения, затем после изменения отправляет уведомления только по
 * появившимся. Сравнение идёт по сигнатуре ресурса и пары вхождений.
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

        /** @var array<string, callable(): list<ScheduleConflict>> $sources */
        $sources = [
            'domain:' . $domainId->value => fn (): array => $this->detect->forDomain($domainId),
        ];

        $studentIds = [];
        $teacherIds = [];

        foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
            $teacherId = $plan->teacherId()?->value;
            if ($teacherId !== null) {
                $teacherIds[$teacherId] = $teacherId;
            }

            $planId = $plan->id();
            if ($planId === null) {
                continue;
            }

            foreach ($this->enrollments->listActiveByPlan($planId) as $enrollment) {
                $studentIds[$enrollment->userId()->value] = $enrollment->userId()->value;
            }
        }

        if ($domain->isTeacherGroup()) {
            $teacherIds[$domain->userId()->value] = $domain->userId()->value;
        }

        foreach ($studentIds as $studentId) {
            $sources['student:' . $studentId] = fn (): array =>
                $this->detect->forStudent(new UserId($studentId));
        }

        foreach ($teacherIds as $teacherId) {
            $sources['teacher:' . $teacherId] = fn (): array =>
                $this->detect->forTeacher(new UserId($teacherId));
        }

        $conflicts = [];

        foreach ($sources as $conflictsForResource) {
            foreach ($conflictsForResource() as $conflict) {
                $conflicts[$this->signature($conflict)] = $conflict;
            }
        }

        return $conflicts;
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

        if ($conflict->resource === ScheduleConflictResource::Student) {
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
            $conflict->first->planeScheduleId,
            $conflict->first->lessonId,
            $conflict->first->interval->start->getTimestamp(),
            $conflict->first->interval->end->getTimestamp(),
            $conflict->second->planeScheduleId,
            $conflict->second->lessonId,
            $conflict->second->interval->start->getTimestamp(),
            $conflict->second->interval->end->getTimestamp(),
            $conflict->overlap->start->getTimestamp(),
            $conflict->overlap->end->getTimestamp(),
        ]);
    }
}
