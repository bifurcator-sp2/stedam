<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\PlanRules;
use DateTimeImmutable;

/**
 * Вход виртуального плана песочницы (docs/scheduler-api-spec.md §4.4).
 *
 * Один виртуальный план — один абстрактный курс с lessonsCount уроками.
 */
final readonly class SandboxVirtualPlan
{
    public function __construct(
        public string $key,
        public string $title,
        public int $lessonsCount,
        public DateTimeImmutable $dateFrom,
        public PlanRules $rules,
    ) {}
}
