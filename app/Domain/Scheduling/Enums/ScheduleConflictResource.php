<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Enums;

/**
 * Ресурс, занятость которого проверяется на пересечения
 * (docs/scheduler.md §2.5.5).
 *
 * Student — ученик по всем его доменам и планам;
 * Teacher — преподаватель (teacher_id плана/владелец group.teacher-домена);
 * Domain  — аномалия планирования внутри одного домена.
 */
enum ScheduleConflictResource: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Domain = 'domain';

    public function label(): string
    {
        return match ($this) {
            self::Student => 'ученик',
            self::Teacher => 'преподаватель',
            self::Domain => 'домен',
        };
    }
}
