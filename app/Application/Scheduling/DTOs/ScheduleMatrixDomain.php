<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Строка матрицы — домен обучения на период.
 */
final readonly class ScheduleMatrixDomain
{
    /**
     * @param list<ScheduleMatrixDay> $days
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $type,
        public string $timezone,
        public array $days,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'type' => $this->type,
            'timezone' => $this->timezone,
            'days' => array_map(
                static fn (ScheduleMatrixDay $day): array => $day->toArray(),
                $this->days,
            ),
        ];
    }
}
