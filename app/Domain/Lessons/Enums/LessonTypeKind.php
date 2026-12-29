<?php

declare(strict_types=1);

namespace App\Domain\Lessons\Enums;

/**
 * Назначение типа урока.
 *
 *  - Session (занятие) — ставится в расписание и влияет на продолжительность
 *    курса (duration плана, date_to);
 *  - Assignment (задание) — не ставится в расписание и не влияет на его
 *    продолжительность, но входит в последовательность курса и в прогресс.
 *
 * Хранится в справочнике `lesson_types.kind`. Бизнес-код не должен
 * проверять коды типов (`home_work`, `ind_work`): только это значение.
 */
enum LessonTypeKind: string
{
    case Session = 'session';
    case Assignment = 'assignment';

    public function isScheduled(): bool
    {
        return $this === self::Session;
    }

    public function affectsDuration(): bool
    {
        return $this === self::Session;
    }
}
