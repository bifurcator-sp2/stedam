<?php

declare(strict_types=1);

namespace App\Domain\Course\Events;

use App\Domain\Course\ValueObjects\CourseId;

/**
 * Курс изменён: шапка, темы или состав уроков.
 *
 * Публикуется Application-слоем (EditCourseHeaderAction) после успешного
 * save(). Слушателей в контуре курсов больше нет: прогресс учеников теперь
 * пересчитывается контекстом Scheduling по планам (plane_schedules_users).
 */
final readonly class CourseChanged
{
    public function __construct(
        public CourseId $courseId,
    ) {}
}
