<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

use App\Application\Scheduling\DTOs\CourseLessonEntry;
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
     * Упорядоченные id всех уроков опубликованного курса (занятий и заданий).
     * null — курс не найден или не опубликован.
     *
     * Для расписания и продолжительности используйте
     * publishedScheduledLessonIds().
     *
     * @return list<int>|null
     */
    public function publishedLessonIds(int $courseId): ?array;

    /**
     * Упорядоченные уроки опубликованного курса с назначением типа
     * (занятие/задание). null — курс не найден или не опубликован.
     *
     * Нужно для последовательной выдачи learns и проверки, что ученик
     * стартует именно следующий урок курса.
     *
     * @return list<CourseLessonEntry>|null
     */
    public function publishedLessonEntries(int $courseId): ?array;

    /**
     * Упорядоченные id занятий опубликованного курса: только kind=session.
     * Именно они ставятся в расписание и определяют duration/date_to плана.
     * null — курс не найден или не опубликован.
     *
     * @return list<int>|null
     */
    public function publishedScheduledLessonIds(int $courseId): ?array;

    /**
     * Курс целиком для расчёта прогресса плана (docs/scheduler.md §2.3.3,
     * §2.6). В отличие от publishedLessonIds(), исторический курс может
     * быть уже снят с публикации — прогресс по нему всё равно считается.
     * null — курса нет или он удалён.
     */
    public function course(int $courseId): ?Course;
}
