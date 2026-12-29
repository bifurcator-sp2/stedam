<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Course\Entities\Course;
use App\Domain\Course\Entities\CourseLesson;
use App\Domain\Course\Entities\CourseTheme;
use App\Domain\Course\ValueObjects\CourseDescription;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\CourseThemeId;
use App\Domain\Course\ValueObjects\CourseTitle;
use App\Domain\Course\ValueObjects\LessonId;
use App\Domain\Course\ValueObjects\Locale;
use App\Domain\Course\ValueObjects\NextLessonThreshold;
use App\Domain\Course\ValueObjects\ThresholdMultiplier;
use App\Domain\Course\ValueObjects\UserId;

/**
 * Доменный курс для in-memory тестов Scheduling (прогресс плана).
 *
 * Собирается без БД: id и темы задаются явно. Нужен только стратегиям
 * прогресса (countLessons/flatLessons).
 */
final class CourseFactory
{
    /**
     * @param list<int> $lessonIds
     */
    public static function withLessons(
        int $courseId,
        array $lessonIds,
        bool $published = true,
        bool $platform = false,
        ?int $userId = null,
    ): Course {
        $lessons = [];
        foreach (array_values($lessonIds) as $index => $lessonId) {
            $lessons[] = CourseLesson::create(
                new LessonId((int) $lessonId),
                $index + 1,
            );
        }

        return Course::restore(
            id: new CourseId($courseId),
            userId: $userId !== null ? new UserId($userId) : null,
            title: new CourseTitle('Тестовый курс'),
            description: CourseDescription::empty(),
            locale: new Locale('ru'),
            nextLessonThreshold: new NextLessonThreshold(0.6),
            thresholdMultiplier: ThresholdMultiplier::default(),
            taxId: null,
            themes: [
                CourseTheme::restore(
                    new CourseThemeId(1),
                    'Тема 1',
                    1,
                    $lessons,
                ),
            ],
            updatedAt: null,
            published: $published,
            platform: $platform,
        );
    }
}
