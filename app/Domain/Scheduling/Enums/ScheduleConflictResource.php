<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Enums;

/**
 * Ресурс, занятость которого проверяется на пересечения
 * (docs/scheduler.md §2.5.5).
 *
 * Student — ученик по всем его доменам и планам;
 * Teacher — преподаватель (teacher_id плана/владелец group.teacher-домена);
 * User    — конкретный пользователь по всем расписаниям, к которым он
 *           имеет отношение: ученик, преподаватель и владелец personal-домена.
 *           Вхождения обеих ролей сравниваются в одном наборе;
 * Domain  — аномалия планирования внутри одного домена.
 */
enum ScheduleConflictResource: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case User = 'user';
    case Domain = 'domain';

    public function label(): string
    {
        return match ($this) {
            self::Student => 'ученик',
            self::Teacher => 'преподаватель',
            self::User => 'пользователь',
            self::Domain => 'домен',
        };
    }
}
