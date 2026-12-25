<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\LocalDate;

/**
 * Отчёт о достижимости доменных целей (минимум уроков, полное заполнение).
 *
 * Цели не являются жёсткими ограничениями: планировщик делает, что может,
 * а отчёт показывает, какие дни и насколько не дотягивают до цели.
 */
final readonly class SchedulePlanningReport
{
    /**
     * @param array<string, array<string, mixed>> $goals
     * @param list<string> $messages
     */
    public function __construct(
        public int $learnDomainId,
        public string $timezone,
        public LocalDate $dateFrom,
        public LocalDate $dateTo,
        public bool $periodical,
        public bool $ok,
        public array $goals,
        public array $messages,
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
            'periodical' => $this->periodical,
            'ok' => $this->ok,
            'goals' => $this->goals,
            'messages' => $this->messages,
        ];
    }
}
