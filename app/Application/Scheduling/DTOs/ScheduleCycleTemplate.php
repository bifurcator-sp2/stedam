<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Образец «штампа» одного периода периодичного расписания: n недель без дат,
 * с днями недели и теми же слотами/записями, что и в песочнице.
 */
final readonly class ScheduleCycleTemplate
{
    /**
     * @param list<array<string, mixed>> $weeks
     */
    public function __construct(
        public int $learnDomainId,
        public string $timezone,
        public string $period,
        public int $periodLength,
        public array $weeks,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'learn_domain_id' => $this->learnDomainId,
            'timezone' => $this->timezone,
            'period' => $this->period,
            'period_length' => $this->periodLength,
            'weeks' => $this->weeks,
        ];
    }
}
