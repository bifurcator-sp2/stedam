<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

/**
 * Оценки прохождений по учебному плану (порт Learn → Scheduling,
 * docs/scheduler.md §2.6: LearnProgressPort).
 *
 * Прогресс плана считается только по learns с тем же plane_schedule_id,
 * поэтому один и тот же урок в разных планах и доменах не смешивается
 * (docs/scheduler.md §2.3.5, §2.11 п.5).
 */
interface LearnProgressPortInterface
{
    /**
     * Оценки уроков плана для ученика: [lesson_id => grade|null].
     *
     * Берётся последнее оценённое прохождение по каждому уроку плана.
     * Уроки без оценённого прохождения получают null (но присутствуют в
     * результате). Шкала — 0..1.
     *
     * @param list<int> $lessonIds
     * @return array<int, float|null>
     */
    public function gradesForPlan(int $planeScheduleId, int $studentId, array $lessonIds): array;
}
