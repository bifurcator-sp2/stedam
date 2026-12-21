<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\LearnProgressPortInterface;

/**
 * Настраиваемый порт оценок learns плана для application-тестов.
 */
final class FakeLearnProgressPort implements LearnProgressPortInterface
{
    /** @var array<string, float|null> */
    public array $grades = [];

    /** @var list<array{plane_schedule_id: int, student_id: int, lesson_ids: list<int>}> */
    public array $calls = [];

    public function setGrade(int $planeScheduleId, int $lessonId, ?float $grade): void
    {
        $this->grades[$this->key($planeScheduleId, $lessonId)] = $grade;
    }

    public function gradesForPlan(int $planeScheduleId, int $studentId, array $lessonIds): array
    {
        $this->calls[] = [
            'plane_schedule_id' => $planeScheduleId,
            'student_id' => $studentId,
            'lesson_ids' => $lessonIds,
        ];

        $result = [];

        foreach ($lessonIds as $lessonId) {
            $result[$lessonId] = $this->grades[$this->key($planeScheduleId, $lessonId)] ?? null;
        }

        return $result;
    }

    private function key(int $planeScheduleId, int $lessonId): string
    {
        return $planeScheduleId . ':' . $lessonId;
    }
}
