<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\DTOs\CourseLessonEntry;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\CourseDescription;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\CourseTitle;
use App\Domain\Course\ValueObjects\Locale;
use App\Domain\Course\ValueObjects\NextLessonThreshold;
use App\Domain\Course\ValueObjects\ThresholdMultiplier;
use App\Domain\Course\ValueObjects\UserId;
use App\Domain\Lessons\Enums\LessonTypeKind;

final class FakeCourseCatalog implements CourseCatalogPortInterface
{
    /** @var array<int, list<int>> */
    private array $lessonIds = [];

    /** @var array<int, bool> */
    private array $published = [];

    /** @var array<int, array<int, true>> courseId => [lessonId => true] */
    private array $assignmentLessons = [];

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
     * Задать курс с человекочитаемым названием (для отчётов/уведомлений).
     */
    public function setCourseTitle(int $courseId, string $title): void
    {
        $this->courses[$courseId] = Course::restore(
            id: new CourseId($courseId),
            userId: null,
            title: new CourseTitle($title),
            description: CourseDescription::empty(),
            locale: new Locale('ru'),
            nextLessonThreshold: new NextLessonThreshold(0.6),
            thresholdMultiplier: ThresholdMultiplier::default(),
            taxId: null,
            themes: [],
            updatedAt: null,
            published: $this->published[$courseId] ?? true,
            platform: false,
        );
    }

    /**
     * @param  list<int>  $lessonIds
     */
    public function addCourse(
        int $courseId,
        array $lessonIds,
        bool $published = true,
        bool $platform = false,
        ?int $userId = null,
        array $assignmentLessonIds = [],
    ): void {
        $this->lessonIds[$courseId] = array_values($lessonIds);
        $this->published[$courseId] = $published;
        $this->assignmentLessons[$courseId] = array_fill_keys(
            array_values($assignmentLessonIds),
            true,
        );

        // Сущность нужна только там, где планировщику важны метка platform
        // и автор курса (teacher_id плана). Иначе курс остаётся без entity,
        // как и раньше.
        if ($platform || $userId !== null) {
            $this->courses[$courseId] = Course::restore(
                id: new CourseId($courseId),
                userId: $userId !== null ? new UserId($userId) : null,
                title: new CourseTitle('Тестовый курс'),
                description: CourseDescription::empty(),
                locale: new Locale('ru'),
                nextLessonThreshold: new NextLessonThreshold(0.6),
                thresholdMultiplier: ThresholdMultiplier::default(),
                taxId: null,
                themes: [],
                updatedAt: null,
                published: $published,
                platform: $platform,
            );
        }
    }

    public function publishedLessonEntries(int $courseId): ?array
    {
        $ids = $this->publishedLessonIds($courseId);

        if ($ids === null) {
            return null;
        }

        return array_map(
            fn (int $lessonId): CourseLessonEntry => new CourseLessonEntry(
                lessonId: $lessonId,
                kind: isset($this->assignmentLessons[$courseId][$lessonId])
                    ? LessonTypeKind::Assignment
                    : LessonTypeKind::Session,
            ),
            $ids,
        );
    }

    public function publishedScheduledLessonIds(int $courseId): ?array
    {
        $entries = $this->publishedLessonEntries($courseId);

        if ($entries === null) {
            return null;
        }

        return array_values(array_map(
            static fn (CourseLessonEntry $entry): int => $entry->lessonId,
            array_filter($entries, static fn (CourseLessonEntry $e): bool => $e->isScheduled()),
        ));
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
        if (! isset($this->lessonIds[$courseId]) || ! ($this->published[$courseId] ?? false)) {
            return null;
        }

        return $this->lessonIds[$courseId];
    }
}
