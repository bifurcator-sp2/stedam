<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\ScheduleDate;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use DateTimeImmutable;
use LogicException;

final class FakeLearnSchedulePort implements LearnSchedulePortInterface
{
    /** @var array<string, Learn> */
    public array $items = [];

    public int $nextId = 1;

    public int $scheduleCalls = 0;

    public int $rescheduleCalls = 0;

    public int $assignCalls = 0;

    public bool $failOnNextSchedule = false;

    public function schedule(
        UserId $studentId,
        LessonId $lessonId,
        LearnDomainId $learnDomainId,
        PlaneScheduleId $planeScheduleId,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
    ): Learn {
        if ($this->failOnNextSchedule) {
            $this->failOnNextSchedule = false;
            throw new \RuntimeException('FakeLearnSchedulePort: forced failure');
        }

        $key = sprintf(
            'plan:%d:%d:%d:%d',
            $planeScheduleId->value,
            $learnDomainId->value,
            $studentId->value,
            $lessonId->value,
        );

        if (isset($this->items[$key])) {
            return $this->items[$key];
        }

        $this->scheduleCalls++;

        $learn = Learn::schedule(
            userId: $studentId,
            lessonId: $lessonId,
            scheduleDate: new ScheduleDate($scheduledAt),
            now: $now,
            learnDomainId: $learnDomainId->value,
            planeScheduleId: $planeScheduleId->value,
        )->withId(new LearnId($this->nextId++));

        return $this->items[$key] = $learn;
    }

    public function assignUnscheduled(
        UserId $studentId,
        LessonId $lessonId,
        LearnDomainId $learnDomainId,
        PlaneScheduleId $planeScheduleId,
        DateTimeImmutable $now,
    ): Learn {
        $key = sprintf(
            'plan:%d:%d:%d:%d',
            $planeScheduleId->value,
            $learnDomainId->value,
            $studentId->value,
            $lessonId->value,
        );

        if (isset($this->items[$key])) {
            return $this->items[$key];
        }

        $this->assignCalls++;

        $learn = Learn::assign(
            userId: $studentId,
            lessonId: $lessonId,
            now: $now,
            learnDomainId: $learnDomainId->value,
            planeScheduleId: $planeScheduleId->value,
        )->withId(new LearnId($this->nextId++));

        return $this->items[$key] = $learn;
    }

    public function listForPlanUser(
        PlaneScheduleId $planeScheduleId,
        UserId $studentId,
    ): array {
        $learns = array_values(array_filter(
            $this->items,
            static fn (Learn $learn): bool => $learn->planeScheduleId() === $planeScheduleId->value
                && $learn->userId()->value === $studentId->value,
        ));

        usort($learns, static fn (Learn $a, Learn $b): int =>
            $a->id()?->value <=> $b->id()?->value
        );

        return $learns;
    }

    public function listScheduledUnstarted(PlaneScheduleId $planeScheduleId): array
    {
        $learns = array_values(array_filter(
            $this->items,
            static fn (Learn $learn): bool => $learn->planeScheduleId() === $planeScheduleId->value
                && $learn->status() === LearnStatus::Scheduled
                && $learn->startedAt() === null
                && !$learn->isArchived(),
        ));

        usort($learns, static fn (Learn $a, Learn $b): int =>
            $a->scheduleDate()?->value->getTimestamp() <=> $b->scheduleDate()?->value->getTimestamp()
            ?: $a->id()?->value <=> $b->id()?->value
        );

        return $learns;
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
        $this->rescheduleCalls++;

        return $learn;
    }

    public function hasStartedLearns(PlaneScheduleId $planeScheduleId): bool
    {
        foreach ($this->items as $learn) {
            if ($learn->planeScheduleId() !== $planeScheduleId->value) {
                continue;
            }

            if (in_array($learn->status(), [
                LearnStatus::InProgress,
                LearnStatus::Done,
                LearnStatus::Graded,
            ], true)) {
                return true;
            }
        }

        return false;
    }

    public function archiveFutureScheduledForUser(
        PlaneScheduleId $planeScheduleId,
        UserId $studentId,
        DateTimeImmutable $now,
    ): int {
        $archived = 0;

        foreach ($this->listScheduledUnstarted($planeScheduleId) as $learn) {
            if ($learn->userId()->value !== $studentId->value) {
                continue;
            }

            $scheduleDate = $learn->scheduleDate()?->value;
            if ($scheduleDate === null || $scheduleDate->getTimestamp() <= $now->getTimestamp()) {
                continue;
            }

            $learn->archive($now);
            $archived++;
        }

        return $archived;
    }

    public function deleteUnstartedForPlan(PlaneScheduleId $planeScheduleId): int
    {
        $deleted = 0;

        foreach ($this->items as $key => $learn) {
            if ($learn->planeScheduleId() !== $planeScheduleId->value) {
                continue;
            }

            if (in_array($learn->status(), [LearnStatus::Created, LearnStatus::Scheduled], true)
                && $learn->startedAt() === null
                && !$learn->isArchived()
            ) {
                unset($this->items[$key]);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @return list<Learn>
     */
    public function all(): array
    {
        return array_values($this->items);
    }
}
