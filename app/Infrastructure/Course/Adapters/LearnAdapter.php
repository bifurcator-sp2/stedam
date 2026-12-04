<?php

declare(strict_types=1);

namespace App\Infrastructure\Course\Adapters;

use App\Application\Course\Ports\LearnPortInterface;
use App\Domain\Course\ValueObjects\LessonId as CourseLessonId;
use App\Domain\Course\ValueObjects\UserId as CourseUserId;
use App\Domain\Learn\Enums\LearnStatus;
use App\Models\Learn as LearnModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Адаптер курсов → Learn.
 *
 * ВАЖНО: шкалы разные!
 *  - Learn\Grade: 0..100
 *  - Course\CourseGrade: 0..1
 * Оценка хранится в learn_grades.grade уже как доля 0..1, наружу отдаём 0..1.
 *
 * Прохождения курс не создаёт: назначение — только факт «курс выдан».
 * Снятие удаляет лишь не начатые прохождения (status ∈ {created, scheduled},
 * started_at IS NULL), начатые и сданные не трогаются.
 */
final readonly class LearnAdapter implements LearnPortInterface
{
    public function deleteUnstarted(CourseUserId $studentId, CourseLessonId $lessonId): bool
    {
        // Начатые (in_progress) и завершённые (done/graded) не трогаем:
        // у ученика могла остаться сданная работа. started_at IS NULL —
        // страховка для created/scheduled, которые ученик уже открыл.
        $deleted = LearnModel::query()
            ->where('user_id', $studentId->value)
            ->where('lesson_id', $lessonId->value)
            ->whereIn('status', [LearnStatus::Created->value, LearnStatus::Scheduled->value])
            ->whereNull('started_at')
            ->delete();

        return $deleted > 0;
    }

    public function gradeOf(CourseUserId $studentId, CourseLessonId $lessonId): ?float
    {
        $grade = LearnModel::query()
            ->where('user_id', $studentId->value)
            ->where('lesson_id', $lessonId->value)
            ->where('status', LearnStatus::Graded->value)
            ->orderByDesc('complete_date')
            ->with('latestGrade')
            ->first()
            ?->latestGrade?->grade;

        return $grade === null ? null : $this->normalize((float) $grade);
    }

    public function gradesOf(CourseUserId $studentId, array $lessonIds): array
    {
        $ids = array_map(static fn (CourseLessonId $id): int => $id->value, $lessonIds);

        if ($ids === []) {
            return [];
        }

        // Одна строка на урок: если по уроку несколько прохождений — берём
        // последнее оценённое.
        $rows = LearnModel::query()
            ->where('user_id', $studentId->value)
            ->whereIn('lesson_id', $ids)
            ->where('status', LearnStatus::Graded->value)
            ->orderBy('complete_date')
            ->with('latestGrade')
            ->get(['id', 'lesson_id', 'complete_date']);

        $result = array_fill_keys($ids, null);

        foreach ($rows as $row) {
            if ($row->latestGrade?->grade === null) {
                continue;
            }
            $lessonId = (int) $row->lesson_id;
            $result[$lessonId] = $this->normalize((float) $row->latestGrade->grade);
        }

        return $result;
    }

    public function isGraded(CourseUserId $studentId, CourseLessonId $lessonId): bool
    {
        return LearnModel::query()
            ->where('user_id', $studentId->value)
            ->where('lesson_id', $lessonId->value)
            ->where('status', LearnStatus::Graded->value)
            ->exists();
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
