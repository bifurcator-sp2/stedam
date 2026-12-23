<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Support;

/**
 * Человекочитаемое описание конфликта в слоте расписания.
 */
final class ScheduleSlotConflict
{
    /**
     * @param list<string> $labels подписи уроков в слоте в порядке приоритета
     */
    public static function describe(array $labels): ?string
    {
        if (count($labels) < 2) {
            return null;
        }

        $existing = $labels[0];
        $placed = array_slice($labels, 1);
        $placedText = implode(', ', $placed);
        $allText = implode(', ', $labels);

        if (count($placed) === 1) {
            return "Урок {$placedText} поставлен в расписание поверх урока(ов) из других курсов. В этом слоте уже должны быть уроки: {$allText}.";
        }

        return "Уроки {$placedText} поставлены в расписание поверх урока(ов) из других курсов. В этом слоте уже должны быть уроки: {$allText}.";
    }
}
