<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use DateTimeImmutable;

/**
 * Ещё не сохранённый учебный план: данные, которых достаточно для расчёта
 * вхождений и date_to (id и date_to появляются после планирования).
 */
final readonly class PlaneScheduleDraft
{
    private function __construct(
        public LearnDomainId $learnDomainId,
        public UserId $userId,
        public ?UserId $teacherId,
        public PlanObject $object,
        public DateTimeImmutable $dateFrom,
        public int $durationHours,
        public PlanRules $rules,
    ) {}

    public static function create(
        LearnDomainId $learnDomainId,
        UserId $userId,
        ?UserId $teacherId,
        PlanObject $object,
        DateTimeImmutable $dateFrom,
        int $durationHours,
        ?PlanRules $rules = null,
    ): self {
        if ($durationHours <= 0) {
            throw InvalidPlan::nonPositiveDuration();
        }

        return new self(
            $learnDomainId,
            $userId,
            $teacherId,
            $object,
            $dateFrom,
            $durationHours,
            $rules ?? PlanRules::none(),
        );
    }
}
