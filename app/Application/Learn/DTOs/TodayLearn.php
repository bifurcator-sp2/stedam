<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Занятие ученика, запланированное на текущий локальный день домена.
 *
 * Проекция строки learns + домена/урока для маршрута «расписание на сегодня».
 * Плановое время — абсолютный момент schedule_date; локальные дата/время
 * считаются в timezone домена (для legacy-строк без домена — в app timezone).
 */
final readonly class TodayLearn
{
    public function __construct(
        public int $learnId,
        public int $lessonId,
        public ?string $lessonTitle,
        public ?int $learnDomainId,
        public ?string $domainTitle,
        public ?string $domainType,
        public string $timezone,
        public ?int $planeScheduleId,
        public ?string $object,
        public ?int $objectId,
        public string $status,
        public DateTimeImmutable $scheduleDate,
        public string $localDate,
        public string $startLocal,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->learnId,
            'lesson_id' => $this->lessonId,
            'lesson_title' => $this->lessonTitle,
            'learn_domain_id' => $this->learnDomainId,
            'domain_title' => $this->domainTitle,
            'domain_type' => $this->domainType,
            'timezone' => $this->timezone,
            'plane_schedule_id' => $this->planeScheduleId,
            'object' => $this->object,
            'object_id' => $this->objectId,
            'status' => $this->status,
            'schedule_date' => $this->scheduleDate->format(DateTimeInterface::ATOM),
            'local_date' => $this->localDate,
            'start_local' => $this->startLocal,
        ];
    }
}
