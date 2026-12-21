<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Scheduling\Ports\LearnProgressPortInterface;
use App\Domain\Learn\Enums\LearnStatus;
use App\Models\Learn as LearnModel;
use Illuminate\Support\Facades\Log;

/**
 * Адаптер Scheduling → Learn: оценки уроков в рамках одного плана.
 *
 * В отличие от LearnAdapter курсов, здесь жёсткий фильтр по
 * plane_schedule_id: прогресс плана не смешивает прохождения того же урока
 * из других планов/доменов (docs/scheduler.md §2.3.5).
 */
final readonly class EloquentLearnProgressAdapter implements LearnProgressPortInterface
{
    public function gradesForPlan(int $planeScheduleId, int $studentId, array $lessonIds): array
    {
        $ids = array_values(array_map('intval', $lessonIds));

        if ($ids === []) {
            return [];
        }

        // Одна строка на урок: при нескольких прохождениях в рамках плана
        // берём последнее оценённое (порядок complete_date).
        $rows = LearnModel::query()
            ->where('user_id', $studentId)
            ->where('plane_schedule_id', $planeScheduleId)
            ->whereIn('lesson_id', $ids)
            ->where('status', LearnStatus::Graded->value)
            ->orderBy('complete_date')
            ->with('latestGrade')
            ->get(['id', 'lesson_id', 'complete_date']);

        $result = array_fill_keys($ids, null);

        foreach ($rows as $row) {
            $grade = $row->latestGrade?->grade;

            if ($grade === null) {
                continue;
            }

            $result[(int) $row->lesson_id] = $this->normalize((float) $grade);
        }

        return $result;
    }

    /**
     * learn_grades.grade уже 0..1; защищаемся от мусора в БД.
     */
    private function normalize(float $grade): float
    {
        if ($grade < 0.0 || $grade > 1.0) {
            Log::warning('Learn grade out of range', ['grade' => $grade]);

            return max(0.0, min(1.0, $grade));
        }

        return $grade;
    }
}
