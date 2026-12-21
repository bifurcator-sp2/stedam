<?php

declare(strict_types=1);

namespace App\Domain\Course\Entities;

use App\Domain\Course\Exceptions\InvalidCourseOrder;
use App\Domain\Course\ValueObjects\LessonId;

/**
 * Урок внутри темы курса (аналог course_theme_lessons).
 *
 * Не путать с доменным Lesson из контекста Lessons: здесь только связь
 * (урок + порядок). Контент и тип урока живут в Lessons,
 * прохождение — в Learn.
 *
 * Иммутабельна на уровне агрегата: изменения проходят через методы Course
 * (после чего возвращается новый экземпляр).
 */
final readonly class CourseLesson
{
    public function __construct(
        private LessonId $lessonId,
        private int $order,
    ) {
        if ($order <= 0) {
            throw InvalidCourseOrder::nonPositive($order);
        }
    }

    public static function create(
        LessonId $lessonId,
        int $order,
    ): self {
        return new self(
            lessonId: $lessonId,
            order: $order,
        );
    }

    public function lessonId(): LessonId
    {
        return $this->lessonId;
    }

    public function order(): int
    {
        return $this->order;
    }

    public function withOrder(int $order): self
    {
        return new self($this->lessonId, $order);
    }

    public function equals(self $other): bool
    {
        return $this->lessonId->equals($other->lessonId);
    }
}
