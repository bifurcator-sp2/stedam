<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Строка вхождения урока в ячейке матрицы расписания.
 */
final readonly class ScheduleMatrixEntry
{
    /**
     * @param list<int> $studentIds
     */
    public function __construct(
        public int $planeScheduleId,
        public int $lessonId,
        public string $object,
        public int $objectId,
        public array $studentIds,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plane_schedule_id' => $this->planeScheduleId,
            'lesson_id' => $this->lessonId,
            'object' => $this->object,
            'object_id' => $this->objectId,
            'student_ids' => $this->studentIds,
        ];
    }
}
