<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Application\Course\Ports\LessonReaderInterface;
use App\Application\Lessons\Ports\LessonTypeQueryInterface;
use App\Application\Scheduling\DTOs\CourseLessonEntry;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\LessonId as CourseLessonId;
use App\Domain\Lessons\Enums\LessonTypeKind;

/**
 * Адаптер Course → Scheduling: отдаёт упорядоченные уроки только
 * опубликованного курса (docs/scheduler.md §2.3.2, §2.3.6).
 */
final readonly class EloquentCourseCatalogAdapter implements CourseCatalogPortInterface
{
    public function __construct(
        private CourseRepositoryInterface $courses,
        private LessonReaderInterface $lessons,
        private LessonTypeQueryInterface $lessonTypes,
    ) {}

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

    public function publishedLessonEntries(int $courseId): ?array
    {
        $course = $this->courses->findById(new CourseId($courseId));

        if ($course === null || !$course->isPublished()) {
            return null;
        }

        $lessonIds = array_values(array_map(
            static fn (array $entry): int => $entry['lesson']->lessonId()->value,
            $course->flatLessons(),
        ));

        $typeCodes = $lessonIds === []
            ? []
            : $this->lessons->typeCodesOf(array_map(
                static fn (int $id): CourseLessonId => new CourseLessonId($id),
                $lessonIds,
            ));
        $kindsByCode = $this->lessonTypes->kindsByCode();

        $result = [];
        foreach ($lessonIds as $lessonId) {
            $code = $typeCodes[$lessonId] ?? null;
            $kind = $code !== null
                ? ($kindsByCode[$code] ?? null)
                : null;

            // Урок без типа/с неизвестным кодом считаем занятием: так ведёт
            // себя колонка lessons.type по умолчанию (class_work).
            $result[] = new CourseLessonEntry(
                lessonId: $lessonId,
                kind: $kind ?? LessonTypeKind::Session,
            );
        }

        return $result;
    }

    public function publishedScheduledLessonIds(int $courseId): ?array
    {
        $entries = $this->publishedLessonEntries($courseId);

        if ($entries === null) {
            return null;
        }

        return array_values(array_map(
            static fn (CourseLessonEntry $entry): int => $entry->lessonId,
            array_filter($entries, static fn (CourseLessonEntry $entry): bool => $entry->isScheduled()),
        ));
    }

    public function course(int $courseId): ?Course
    {
        return $this->courses->findById(new CourseId($courseId));
    }
}
