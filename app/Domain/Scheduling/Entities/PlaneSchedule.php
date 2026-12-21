<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Entities;

use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use DateTimeImmutable;
use LogicException;

/**
 * Учебный план (docs/scheduler.md §2.3.2): что (object), когда
 * (date_from..date_to), где (learn_domain_id).
 *
 * date_to — расчётное поле, но хранится денормализованно. План
 * полуоткрытый: [date_from, date_to).
 */
final class PlaneSchedule
{
    private function __construct(
        private ?PlaneScheduleId $id,
        private UserId $userId,
        private ?UserId $teacherId,
        private DateTimeImmutable $dateFrom,
        private int $duration,
        private DateTimeImmutable $dateTo,
        private PlanObject $object,
        private LearnDomainId $learnDomainId,
        private PlanRules $rules,
        private DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
        private ?DateTimeImmutable $deletedAt = null,
    ) {}

    public static function create(
        UserId $userId,
        ?UserId $teacherId,
        DateTimeImmutable $dateFrom,
        int $duration,
        DateTimeImmutable $dateTo,
        PlanObject $object,
        LearnDomainId $learnDomainId,
        PlanRules $rules,
        DateTimeImmutable $now,
    ): self {
        self::assertValid($dateFrom, $dateTo, $duration);

        return new self(
            id: null,
            userId: $userId,
            teacherId: $teacherId,
            dateFrom: $dateFrom,
            duration: $duration,
            dateTo: $dateTo,
            object: $object,
            learnDomainId: $learnDomainId,
            rules: $rules,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public static function restore(
        PlaneScheduleId $id,
        UserId $userId,
        ?UserId $teacherId,
        DateTimeImmutable $dateFrom,
        int $duration,
        DateTimeImmutable $dateTo,
        PlanObject $object,
        LearnDomainId $learnDomainId,
        PlanRules $rules,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        ?DateTimeImmutable $deletedAt = null,
    ): self {
        self::assertValid($dateFrom, $dateTo, $duration);

        return new self(
            $id,
            $userId,
            $teacherId,
            $dateFrom,
            $duration,
            $dateTo,
            $object,
            $learnDomainId,
            $rules,
            $createdAt,
            $updatedAt,
            $deletedAt,
        );
    }

    public function id(): ?PlaneScheduleId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function teacherId(): ?UserId
    {
        return $this->teacherId;
    }

    public function dateFrom(): DateTimeImmutable
    {
        return $this->dateFrom;
    }

    public function duration(): int
    {
        return $this->duration;
    }

    public function dateTo(): DateTimeImmutable
    {
        return $this->dateTo;
    }

    public function object(): PlanObject
    {
        return $this->object;
    }

    public function learnDomainId(): LearnDomainId
    {
        return $this->learnDomainId;
    }

    public function rules(): PlanRules
    {
        return $this->rules;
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

    public function withId(PlaneScheduleId $id): self
    {
        if ($this->id !== null) {
            throw new LogicException('PlaneSchedule already has an id');
        }

        return new self(
            $id,
            $this->userId,
            $this->teacherId,
            $this->dateFrom,
            $this->duration,
            $this->dateTo,
            $this->object,
            $this->learnDomainId,
            $this->rules,
            $this->createdAt,
            $this->updatedAt,
            $this->deletedAt,
        );
    }

    public function changeDateTo(DateTimeImmutable $dateTo, DateTimeImmutable $now): self
    {
        self::assertValid($this->dateFrom, $dateTo, $this->duration);

        return $this->copy(dateTo: $dateTo, updatedAt: $now);
    }

    public function changeRules(PlanRules $rules, DateTimeImmutable $now): self
    {
        return $this->copy(rules: $rules, updatedAt: $now);
    }

    public function shiftStart(
        DateTimeImmutable $dateFrom,
        DateTimeImmutable $dateTo,
        DateTimeImmutable $now,
    ): self {
        self::assertValid($dateFrom, $dateTo, $this->duration);

        return $this->copy(dateFrom: $dateFrom, dateTo: $dateTo, updatedAt: $now);
    }

    public function softDelete(DateTimeImmutable $now): self
    {
        if ($this->deletedAt !== null) {
            return $this;
        }

        return $this->copy(deletedAt: $now, deletedAtIsSet: true, updatedAt: $now);
    }

    public function equals(self $other): bool
    {
        return $this->id !== null
            && $other->id !== null
            && $this->id->equals($other->id);
    }

    private static function assertValid(
        DateTimeImmutable $dateFrom,
        DateTimeImmutable $dateTo,
        int $duration,
    ): void {
        if ($duration <= 0) {
            throw InvalidPlan::nonPositiveDuration();
        }
        if ($dateTo->getTimestamp() <= $dateFrom->getTimestamp()) {
            throw InvalidPlan::invalidDateRange();
        }
    }

    private function copy(
        ?DateTimeImmutable $dateFrom = null,
        ?DateTimeImmutable $dateTo = null,
        ?PlanRules $rules = null,
        ?DateTimeImmutable $deletedAt = null,
        bool $deletedAtIsSet = false,
        ?DateTimeImmutable $updatedAt = null,
    ): self {
        return new self(
            $this->id,
            $this->userId,
            $this->teacherId,
            $dateFrom ?? $this->dateFrom,
            $this->duration,
            $dateTo ?? $this->dateTo,
            $this->object,
            $this->learnDomainId,
            $rules ?? $this->rules,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
            $deletedAtIsSet ? $deletedAt : $this->deletedAt,
        );
    }
}
