<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

use App\Domain\Course\Entities\Course;

/**
 * Чтение курса для планирования и прогресса (порт Course → Scheduling,
 * docs/scheduler.md §2.6).
 *
 * Планировать можно только опубликованный курс; состав урока берётся в
 * порядке курса (docs/scheduler.md §2.3.2, §2.3.6).
 */
interface CourseCatalogPortInterface
{
    /**
     * Упорядоченные id уроков опубликованного курса.
     * null — курс не найден или не опубликован.
     *
     * @return list<int>|null
     */
    public function publishedLessonIds(int $courseId): ?array;

    /**
     * Курс целиком для расчёта прогресса плана (docs/scheduler.md §2.3.3,
     * §2.6). В отличие от publishedLessonIds(), исторический курс может
     * быть уже снят с публикации — прогресс по нему всё равно считается.
     * null — курса нет или он удалён.
     */
    public function course(int $courseId): ?Course;
}
