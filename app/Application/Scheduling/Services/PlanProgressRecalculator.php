<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\Course\Strategies\CompletionStrategyInterface;
use App\Application\Course\Strategies\GradeStrategyInterface;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\LearnProgressPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use DateTimeImmutable;

/**
 * Пересчёт completion/grade записи ученика по learns её плана
 * (docs/scheduler.md §2.3.3, §2.3.6, §2.6 GetPlanProgressQuery).
 *
 * Используются те же стратегии, что и в main для курсов: completion —
 * доля оценённых уроков, grade — среднее оценок. Входные данные, однако,
 * берутся строго по plane_schedule_id, а состав уроков — из курса плана.
 * Не пишет в БД: сохраняет результат вызывающий Action/Query.
 */
final readonly class PlanProgressRecalculator
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private CourseCatalogPortInterface $catalog,
        private LearnProgressPortInterface $learnProgress,
        private CompletionStrategyInterface $completionStrategy,
        private GradeStrategyInterface $gradeStrategy,
    ) {}

    public function recalculate(
        PlaneScheduleId $planId,
        UserId $studentId,
        DateTimeImmutable $now,
    ): ?PlaneScheduleUser {
        $plan = $this->plans->findById($planId);

        if ($plan === null || $plan->isDeleted()) {
            return null;
        }

        $enrollment = $this->enrollments->findActive($planId, $studentId);

        if ($enrollment === null) {
            return null;
        }

        // В MVP прогресс считается только по курсу.
        if (!$plan->object()->isCourse()) {
            return $enrollment;
        }

        // Курс мог быть удалён — в этом случае оставляем последние
        // сохранённые значения, не обнуляя исторический прогресс.
        $course = $this->catalog->course($plan->object()->objectId);

        if ($course === null) {
            return $enrollment;
        }

        $lessonIds = array_values(array_map(
            static fn (array $entry): int => $entry['lesson']->lessonId()->value,
            $course->flatLessons(),
        ));

        $grades = $this->learnProgress->gradesForPlan(
            $planId->value,
            $studentId->value,
            $lessonIds,
        );

        $gradedFlags = [];
        foreach ($grades as $lessonId => $grade) {
            $gradedFlags[$lessonId] = $grade !== null;
        }

        $completion = $this->completionStrategy->completion($course, $gradedFlags);
        $grade = $this->gradeStrategy->grade($course, $grades);

        return $enrollment->updateProgress(
            completion: $completion->value,
            grade: $grade->value,
            now: $now,
        );
    }
}
