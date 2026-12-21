<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Entities;

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleUserId;
use DateTimeImmutable;
use LogicException;

/**
 * Запись ученика на учебный план (docs/scheduler.md §2.3.3).
 *
 * Единственный источник состава учеников плана и видимости домена.
 * completion/grade — производные агрегаты в [0..1].
 */
final class PlaneScheduleUser
{
    private function __construct(
        private ?PlaneScheduleUserId $id,
        private PlaneScheduleId $planeScheduleId,
        private UserId $userId,
        private UserId $schedulerId,
        private float $completion,
        private float $grade,
        private DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
        private ?DateTimeImmutable $deletedAt = null,
    ) {}

    public static function enroll(
        PlaneScheduleId $planeScheduleId,
        UserId $userId,
        UserId $schedulerId,
        DateTimeImmutable $now,
    ): self {
        return new self(
            id: null,
            planeScheduleId: $planeScheduleId,
            userId: $userId,
            schedulerId: $schedulerId,
            completion: 0.0,
            grade: 0.0,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public static function restore(
        PlaneScheduleUserId $id,
        PlaneScheduleId $planeScheduleId,
        UserId $userId,
        UserId $schedulerId,
        float $completion,
        float $grade,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        ?DateTimeImmutable $deletedAt = null,
    ): self {
        self::assertProgress($completion, $grade);

        return new self(
            $id,
            $planeScheduleId,
            $userId,
            $schedulerId,
            $completion,
            $grade,
            $createdAt,
            $updatedAt,
            $deletedAt,
        );
    }

    public function id(): ?PlaneScheduleUserId
    {
        return $this->id;
    }

    public function planeScheduleId(): PlaneScheduleId
    {
        return $this->planeScheduleId;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function schedulerId(): UserId
    {
        return $this->schedulerId;
    }

    public function completion(): float
    {
        return $this->completion;
    }

    public function grade(): float
    {
        return $this->grade;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function deletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    /**
     * Снять запись ученика (soft delete) — дальнейшее планирование для него
     * останавливается, история записи сохраняется (docs/scheduler.md §2.3.3).
     */
    public function withdraw(DateTimeImmutable $now): self
    {
        if ($this->deletedAt !== null) {
            return $this;
        }

        return new self(
            $this->id,
            $this->planeScheduleId,
            $this->userId,
            $this->schedulerId,
            $this->completion,
            $this->grade,
            $this->createdAt,
            $now,
            $now,
        );
    }

    /**
     * Обновить производный прогресс (docs/scheduler.md §2.3.3).
     *
     * Вручную пользователями не редактируется: метод вызывается только
     * Application-слоем после пересчёта по learns плана.
     */
    public function updateProgress(
        float $completion,
        float $grade,
        DateTimeImmutable $now,
    ): self {
        self::assertProgress($completion, $grade);

        return new self(
            $this->id,
            $this->planeScheduleId,
            $this->userId,
            $this->schedulerId,
            $completion,
            $grade,
            $this->createdAt,
            $now,
            $this->deletedAt,
        );
    }

    public function withId(PlaneScheduleUserId $id): self
    {
        if ($this->id !== null) {
            throw new LogicException('PlaneScheduleUser already has an id');
        }

        return new self(
            $id,
            $this->planeScheduleId,
            $this->userId,
            $this->schedulerId,
            $this->completion,
            $this->grade,
            $this->createdAt,
            $this->updatedAt,
            $this->deletedAt,
        );
    }

    public function equals(self $other): bool
    {
        return $this->id !== null
            && $other->id !== null
            && $this->id->equals($other->id);
    }

    private static function assertProgress(float $completion, float $grade): void
    {
        if ($completion < 0.0 || $completion > 1.0) {
            throw new InvalidScheduleConstraint('Completion must be within [0..1]');
        }
        if ($grade < 0.0 || $grade > 1.0) {
            throw new InvalidScheduleConstraint('Grade must be within [0..1]');
        }
    }
}
