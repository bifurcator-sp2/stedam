<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\Scheduling\Enums\ScheduleConflictResource;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;

/**
 * Доменный сервис предупреждений о пересечениях (docs/scheduler.md §2.5.5).
 *
 * Получает уже рассчитанные вхождения одного ресурса (ученика,
 * преподавателя или домена) и возвращает все попарные пересечения.
 * Ничего не запрещает и не пишет: результат — только предупреждения.
 */
final class ScheduleConflictDetector
{
    /**
     * @param list<ScheduleOccurrence> $occurrences вхождения ресурса
     * @return list<ScheduleConflict> детерминированный список пересечений
     */
    public function detect(
        ScheduleConflictResource $resource,
        int $resourceId,
        array $occurrences,
    ): array {
        if ($resourceId <= 0) {
            throw new InvalidScheduleConstraint('Conflict resource id must be positive');
        }

        $ordered = array_values($occurrences);
        usort(
            $ordered,
            static fn (ScheduleOccurrence $a, ScheduleOccurrence $b): int =>
                $a->interval->start->getTimestamp() <=> $b->interval->start->getTimestamp()
                ?: $a->planeScheduleId <=> $b->planeScheduleId
                ?: $a->lessonId <=> $b->lessonId,
        );

        $conflicts = [];
        $count = count($ordered);

        for ($i = 0; $i < $count; $i++) {
            $first = $ordered[$i];

            for ($j = $i + 1; $j < $count; $j++) {
                $second = $ordered[$j];

                // Вхождения отсортированы по началу: если следующее начинается
                // не раньше конца текущего, пересечься с ним (и со всеми
                // последующими) уже нельзя.
                if ($second->interval->start->getTimestamp() >= $first->interval->end->getTimestamp()) {
                    break;
                }

                if (!$first->interval->overlaps($second->interval)) {
                    continue;
                }

                $overlap = $first->interval->clippedTo(
                    $second->interval->start,
                    $second->interval->end,
                );

                if ($overlap === null) {
                    continue;
                }

                $conflicts[] = new ScheduleConflict(
                    resource: $resource,
                    resourceId: $resourceId,
                    first: $first,
                    second: $second,
                    overlap: $overlap,
                );
            }
        }

        return $conflicts;
    }

    /**
     * Объединить предупреждения нескольких ресурсов (например, ученика и
     * преподавателя) в один читаемый список.
     *
     * @param list<ScheduleConflict> ...$conflictLists
     * @return list<ScheduleConflict>
     */
    public function merge(array ...$conflictLists): array
    {
        $result = [];

        foreach ($conflictLists as $conflicts) {
            foreach ($conflicts as $conflict) {
                $result[] = $conflict;
            }
        }

        return $result;
    }
}
