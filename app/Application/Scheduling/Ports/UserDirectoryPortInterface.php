<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

/**
 * Чтение данных пользователя для payload уведомлений расписания.
 */
interface UserDirectoryPortInterface
{
    /**
     * @return array{id: int, name: string}|null null — пользователь не найден
     */
    public function token(int $userId): ?array;
}
