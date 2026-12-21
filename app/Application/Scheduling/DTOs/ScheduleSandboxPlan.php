<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Сводка по виртуальному плану песочницы.
 */
final readonly class ScheduleSandboxPlan
{
    /**
     * @param array{code: string, message: string}|null $error
     */
    private function __construct(
        public string $key,
        public string $title,
        public int $lessonsCount,
        public DateTimeImmutable $dateFrom,
        public ?DateTimeImmutable $dateTo,
        public int $scheduledLessons,
        public string $status,
        public ?array $error,
    ) {}

    public static function ok(
        string $key,
        string $title,
        int $lessonsCount,
        DateTimeImmutable $dateFrom,
        DateTimeImmutable $dateTo,
        int $scheduledLessons,
    ): self {
        return new self(
            key: $key,
            title: $title,
            lessonsCount: $lessonsCount,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            scheduledLessons: $scheduledLessons,
            status: 'ok',
            error: null,
        );
    }

    public static function failed(
        string $key,
        string $title,
        int $lessonsCount,
        DateTimeImmutable $dateFrom,
        string $message,
    ): self {
        return new self(
            key: $key,
            title: $title,
            lessonsCount: $lessonsCount,
            dateFrom: $dateFrom,
            dateTo: null,
            scheduledLessons: 0,
            status: 'error',
            error: [
                'code' => 'invalid_plan',
                'message' => $message,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'key' => $this->key,
            'title' => $this->title,
            'lessons_count' => $this->lessonsCount,
            'date_from' => $this->dateFrom->setTimezone($utc)->format(DATE_ATOM),
            'date_to' => $this->dateTo?->setTimezone($utc)->format(DATE_ATOM),
            'scheduled_lessons' => $this->scheduledLessons,
            'status' => $this->status,
            'error' => $this->error,
        ];
    }
}
