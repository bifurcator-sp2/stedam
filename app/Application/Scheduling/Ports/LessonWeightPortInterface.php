<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

/**
 * Веса уроков для планирования (docs/scheduler.md §2.5.3).
 *
 * Вес урока — taxonomies.weight связанного узла таксономии; null означает,
 * что вес не задан (урок без таксономии или узел удалён).
 */
interface LessonWeightPortInterface
{
    /**
     * @param list<int> $lessonIds
     * @return array<int, float|null> lesson_id => вес
     */
    public function weightsFor(array $lessonIds): array;
}
