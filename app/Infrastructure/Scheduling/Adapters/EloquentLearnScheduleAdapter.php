<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Learn\Concerns\DrainsLearnEvents;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\StatusLoggerInterface;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\ScheduleDate;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use DateTimeImmutable;
use LogicException;

/**
 * Адаптер Scheduling → Learn: идемпотентно материализует прохождения.
 *
 * Новый Learn сохраняется через reserveId()+insert(): id выделяется до
 * вставки, как это делает StartLearnAction (docs/scheduler.md §2.3.5).
 */
final class EloquentLearnScheduleAdapter implements LearnSchedulePortInterface
{
    use DrainsLearnEvents;

    public function __construct(
        private readonly LearnRepositoryInterface $learns,
        private readonly StatusLoggerInterface $statusLogger,
    ) {}

    public function schedule(
        UserId $studentId,
        LessonId $lessonId,
        LearnDomainId $learnDomainId,
        PlaneScheduleId $planeScheduleId,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
    ): Learn {
        $existing = $this->learns->findActiveForPlan(
            userId: $studentId,
            lessonId: $lessonId,
            planeScheduleId: $planeScheduleId->value,
            learnDomainId: $learnDomainId->value,
        );

        if ($existing !== null) {
            return $existing;
        }

        $learn = Learn::schedule(
            userId: $studentId,
            lessonId: $lessonId,
            scheduleDate: new ScheduleDate($scheduledAt),
            now: $now,
            learnDomainId: $learnDomainId->value,
            planeScheduleId: $planeScheduleId->value,
        );

        $learn = $this->learns->insert($learn->withId($this->learns->reserveId()));
        $this->drainInitialStatus($learn);

        return $learn;
    }

    public function assignUnscheduled(
        UserId $studentId,
        LessonId $lessonId,
        LearnDomainId $learnDomainId,
        PlaneScheduleId $planeScheduleId,
        DateTimeImmutable $now,
    ): Learn {
        $existing = $this->learns->findActiveForPlan(
            userId: $studentId,
            lessonId: $lessonId,
            planeScheduleId: $planeScheduleId->value,
            learnDomainId: $learnDomainId->value,
        );

        if ($existing !== null) {
            return $existing;
        }

        $learn = Learn::assign(
            userId: $studentId,
            lessonId: $lessonId,
            now: $now,
            learnDomainId: $learnDomainId->value,
            planeScheduleId: $planeScheduleId->value,
        );

        $learn = $this->learns->insert($learn->withId($this->learns->reserveId()));
        $this->drainInitialStatus($learn);

        return $learn;
    }

    public function listForPlanUser(
        PlaneScheduleId $planeScheduleId,
        UserId $studentId,
    ): array {
        return $this->learns->listByPlanAndUser(
            $planeScheduleId->value,
            $studentId->value,
        );
    }

    public function listScheduledUnstarted(PlaneScheduleId $planeScheduleId): array
    {
        return $this->learns->listScheduledUnstartedByPlan($planeScheduleId->value);
    }

    public function rescheduleScheduled(
        Learn $learn,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
    ): Learn {
        if ($learn->status() !== LearnStatus::Scheduled || $learn->startedAt() !== null) {
            throw new LogicException('Only unstarted scheduled learns can be rescheduled');
        }

        $learn->reschedule(new ScheduleDate($scheduledAt), $now);
        $saved = $this->learns->save($learn);
        $this->drainLearnEvents($saved);

        return $saved;
    }

    public function hasStartedLearns(PlaneScheduleId $planeScheduleId): bool
    {
        return $this->learns->hasStartedLearnForPlan($planeScheduleId->value);
    }

    public function archiveFutureScheduledForUser(
        PlaneScheduleId $planeScheduleId,
        UserId $studentId,
        DateTimeImmutable $now,
    ): int {
        $archived = 0;

        foreach ($this->learns->listScheduledUnstartedByPlan($planeScheduleId->value) as $learn) {
            if ($learn->userId()->value !== $studentId->value) {
                continue;
            }

            $scheduleDate = $learn->scheduleDate()?->value;
            if ($scheduleDate === null || $scheduleDate->getTimestamp() <= $now->getTimestamp()) {
                continue;
            }

            $learn->archive($now);
            $this->learns->save($learn);
            $archived++;
        }

        return $archived;
    }

    public function deleteUnstartedForPlan(PlaneScheduleId $planeScheduleId): int
    {
        return $this->learns->deleteUnstartedByPlan($planeScheduleId->value);
    }
}
