<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

/**
 * Способ определения слотов домена (docs/scheduler.md §2.4.2).
 *
 * windows — свободные диапазоны (окна); lessons_breaks — расписание уроков
 * с длительностями и перерывами. Для периодического домена доступен только
 * lessons_breaks; отсутствие режима означает legacy-поведение окон.
 */
enum AvailabilityMode: string
{
    case Windows = 'windows';
    case LessonsBreaks = 'lessons_breaks';
}
