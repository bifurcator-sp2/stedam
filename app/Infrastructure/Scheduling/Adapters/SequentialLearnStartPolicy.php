<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Application\Learn\Ports\LearnStartPolicyInterface;
use App\Application\Scheduling\DTOs\CourseLessonEntry;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Стартовать можно только выданный/запланированный Learn и только если это
 * следующий не пройденный урок последовательности курса.
 *
 * Уроки считаются пройденными по статусам done/graded: следующий открывается
 * после отправки предыдущего на проверку (как и выдача следующего занятия).
 * Learn без плана допустим только при наличии schedule_date (ручное
 * планирование учителем); created-прохождение без плана и даты — наследие
 * ручного старта — стартовать нельзя.
 */
final readonly class SequentialLearnStartPolicy implements LearnStartPolicyInterface
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private CourseCatalogPortInterface $catalog,
        private LearnSchedulePortInterface $learns,
    ) {}

    public function assertCanStart(Learn $learn): void
    {
        $planId = $learn->planeScheduleId();

        if ($planId === null) {
            if ($learn->scheduleDate() === null) {
                throw new LearnAccessDenied(
                    'Only a scheduled learn or a learn issued by a study plan can be started'
                );
            }

            return;
        }

        $scheduleId = new PlaneScheduleId($planId);
        $plan = $this->plans->findById($scheduleId);

        if ($plan === null || $plan->isDeleted()) {
            throw new LearnAccessDenied('Study plan is not available');
        }

        if (!$plan->object()->isCourse()) {
            throw new LearnAccessDenied('Only course learn plans can be started');
        }

        $studentId = new UserId($learn->userId()->value);

        if ($this->enrollments->findActive($scheduleId, $studentId) === null) {
            throw new LearnAccessDenied('Student is not enrolled in this study plan');
        }

        $entries = $this->catalog->publishedLessonEntries($plan->object()->objectId);

        if ($entries === null || $entries === []) {
            throw new LearnAccessDenied('Course is not available for learning');
        }

        $position = null;
        foreach ($entries as $index => $entry) {
            /** @var CourseLessonEntry $entry */
            if ($entry->lessonId === $learn->lessonId()->value) {
                $position = $index;
                break;
            }
        }

        if ($position === null) {
            throw new LearnAccessDenied('Lesson is not part of the course');
        }

        $completed = [];

        foreach ($this->learns->listForPlanUser($scheduleId, $learn->userId()) as $planLearn) {
            if (in_array($planLearn->status(), [LearnStatus::Done, LearnStatus::Graded], true)) {
                $completed[$planLearn->lessonId()->value] = true;
            }
        }

        for ($index = 0; $index < $position; $index++) {
            if (!isset($completed[$entries[$index]->lessonId])) {
                throw new LearnAccessDenied(
                    'Only the next lesson in the course sequence can be started'
                );
            }
        }
    }
}
