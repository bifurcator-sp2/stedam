<?php

declare(strict_types=1);

namespace App\Application\Course\DTOs;

use DateTimeImmutable;

/**
 * Экземпляр курса в публичном расписании преподавателя — элемент каталога
 * student-courses. Строка соответствует одному plane_schedules.id, а для
 * опубликованного платформенного курса без публичного плана —
 * самому курсу (planeScheduleId/dateFrom = null).
 */
final readonly class PublicCoursePlan
{
    /**
     * @param  list<array{id: int, title: string|null}>  $breadcrumbs  путь узлов
     *                                                                 таксономии курса от корня к самому узлу
     */
    public function __construct(
        public ?int $planeScheduleId,
        public int $courseId,
        public string $title,
        public string $description,
        public ?DateTimeImmutable $dateFrom,
        public ?int $teacherId,
        public ?string $teacherFullName,
        public ?string $teacherCity,
        public int $lessonsCount,
        public ?float $weight,
        public ?int $taxId,
        public array $breadcrumbs,
        public bool $isEnrolled,
        public bool $wasEnrolled,
        public bool $hasPendingRequest,
        public bool $platform,
    ) {}
}
