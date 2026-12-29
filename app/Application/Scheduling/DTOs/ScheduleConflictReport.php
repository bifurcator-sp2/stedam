<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Локализованный отчёт о пересечениях расписания пользователя.
 */
final readonly class ScheduleConflictReport
{
    /**
     * @param list<array<string, mixed>> $conflicts детализация для фронта
     */
    public function __construct(
        public bool $hasConflicts,
        public string $message,
        public string $report,
        public array $conflicts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'has_conflicts' => $this->hasConflicts,
            'message' => $this->message,
            'report' => $this->report,
            'conflicts' => $this->conflicts,
        ];
    }
}
