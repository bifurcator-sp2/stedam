<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Domain\Course\Entities\Course;

final class FakeCourseCatalog implements CourseCatalogPortInterface
{
    /** @var array<int, list<int>> */
    private array $lessonIds = [];

    /** @var array<int, bool> */
    private array $published = [];

    /** @var array<int, Course> */
    private array $courses = [];

    public function addCourseEntity(Course $course): void
    {
        $id = $course->id()?->value;

        if ($id === null) {
            throw new \LogicException('FakeCourseCatalog: course must have an id');
        }

        $this->courses[$id] = $course;
    }

    public function course(int $courseId): ?Course
    {
        return $this->courses[$courseId] ?? null;
    }

    /**
     * @param list<int> $lessonIds
     */
    public function addCourse(int $courseId, array $lessonIds, bool $published = true): void
    {
        $this->lessonIds[$courseId] = array_values($lessonIds);
        $this->published[$courseId] = $published;
    }

    public function unpublish(int $courseId): void
    {
        $this->published[$courseId] = false;
    }

    public function forgetCourse(int $courseId): void
    {
        unset($this->courses[$courseId], $this->lessonIds[$courseId], $this->published[$courseId]);
    }

    public function publishedLessonIds(int $courseId): ?array
    {
        if (!isset($this->lessonIds[$courseId]) || !($this->published[$courseId] ?? false)) {
            return null;
        }

        return $this->lessonIds[$courseId];
    }
}
