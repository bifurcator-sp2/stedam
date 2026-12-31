<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Занятие ученика в одной из лент расписания (incoming/outdated/grades/now).
 *
 * Плановое время — абсолютный момент schedule_date; локальные дата/время
 * считаются в timezone домена (для legacy-строк без домена — в app timezone).
 * У learns без schedule_date (created) плановые дата/время равны null, а
 * relative_time считается от status_date/created_at.
 * pre_grade/grade — значения последней строки learn_grades, если она есть.
 */
final readonly class StudentLearnItem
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
        public ?float $preGrade,
        public ?float $grade,
        public ?DateTimeImmutable $scheduleDate,
        public ?string $localDate,
        public ?string $startLocal,
        public string $relativeTime,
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
            'pre_grade' => $this->preGrade,
            'grade' => $this->grade,
            'schedule_date' => $this->scheduleDate?->format(DateTimeInterface::ATOM),
            'local_date' => $this->localDate,
            'start_local' => $this->startLocal,
            'relative_time' => $this->relativeTime,
        ];
    }
}
