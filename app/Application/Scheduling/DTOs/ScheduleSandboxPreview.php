<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\LocalDate;

/**
 * Read-model ответа песочницы расписания (docs/scheduler-api-spec.md §4.4).
 */
final readonly class ScheduleSandboxPreview
{
    /**
     * @param list<string> $comments
     * @param list<ScheduleSandboxPlan> $plans
     * @param list<ScheduleSandboxDay> $days
     */
    public function __construct(
        public int $learnDomainId,
        public string $timezone,
        public LocalDate $dateFrom,
        public LocalDate $dateTo,
        public int $backgroundPlanCount,
        public array $comments,
        public array $plans,
        public array $days,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'learn_domain_id' => $this->learnDomainId,
            'timezone' => $this->timezone,
            'date_from' => $this->dateFrom->value,
            'date_to' => $this->dateTo->value,
            'background_plan_count' => $this->backgroundPlanCount,
            'comments' => $this->comments,
            'plans' => array_map(
                static fn (ScheduleSandboxPlan $plan): array => $plan->toArray(),
                $this->plans,
            ),
            'days' => array_map(
                static fn (ScheduleSandboxDay $day): array => $day->toArray(),
                $this->days,
            ),
        ];
    }
}
