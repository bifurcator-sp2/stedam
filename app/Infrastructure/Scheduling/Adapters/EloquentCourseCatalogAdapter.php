<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\CourseId;

/**
 * Адаптер Course → Scheduling: отдаёт упорядоченные уроки только
 * опубликованного курса (docs/scheduler.md §2.3.2, §2.3.6).
 */
final readonly class EloquentCourseCatalogAdapter implements CourseCatalogPortInterface
{
    public function __construct(private CourseRepositoryInterface $courses) {}

    public function publishedLessonIds(int $courseId): ?array
    {
        $course = $this->courses->findById(new CourseId($courseId));

        if ($course === null || !$course->isPublished()) {
            return null;
        }

        return array_values(array_map(
            static fn (array $entry): int => $entry['lesson']->lessonId()->value,
            $course->flatLessons(),
        ));
    }

    public function course(int $courseId): ?Course
    {
        return $this->courses->findById(new CourseId($courseId));
    }
}
