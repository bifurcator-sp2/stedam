<?php

declare(strict_types=1);

namespace App\Application\Learn\Ports;

use App\Application\Learn\DTOs\TodayLearn;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Чтение «расписания ученика на сегодня» по всем его доменам.
 *
 * Источник — learns ученика с schedule_date (занятия) и их домены. Одна
 * выборка отдаёт записи из всех доменов в одном списке; порядок — по
 * времени начала (schedule_date) по возрастанию.
 */
interface TodayLearnsQueryInterface
{
    /**
     * @return list<TodayLearn>
     */
    public function forUser(UserId $userId): array;
}
