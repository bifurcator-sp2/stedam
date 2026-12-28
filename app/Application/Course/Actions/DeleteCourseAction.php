<?php

declare(strict_types=1);

namespace App\Application\Course\Actions;

use App\Application\Course\Context\CourseViewerContext;
use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\Course\ValueObjects\CourseId;
use Throwable;

/**
 * Удаление курса.
 *
 * Удаляет только сам курс вместе с составом (темы/уроки) в одной
 * транзакции. Назначения на курс больше не существуют: контур
 * CourseAssignment удалён, запись учеников идёт через планы расписания
 * (plane_schedules_users). Планы, ссылающиеся на удалённый курс, остаются
 * как есть — их object_id не имеет FK на courses.
 *
 * Права: владелец курса; системный курс (userId = null) — только admin.
 */
final readonly class DeleteCourseAction
{
    public function __construct(
        private CourseRepositoryInterface $courses,
        private TransactionManagerInterface $transaction,
    ) {}

    /**
     * @throws CourseNotFound
     * @throws CourseAccessDenied
     * @throws Throwable
     */
    public function execute(CourseViewerContext $viewer, CourseId $courseId): void
    {
        $this->transaction->transactional(function () use ($viewer, $courseId): void {
            $course = $this->courses->findById($courseId)
                ?? throw CourseNotFound::withId($courseId->value);

            if (!$viewer->canEdit($course->userId())) {
                throw CourseAccessDenied::edit($courseId->value);
            }

            $this->courses->delete($courseId);
        });
    }
}
