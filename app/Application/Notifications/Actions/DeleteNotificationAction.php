<?php

declare(strict_types=1);

namespace App\Application\Notifications\Actions;

use App\Application\Notifications\Ports\NotificationsWriteInterface;

/**
 * Удаление одного уведомления текущего получателя.
 *
 * Ответственность Action:
 *   — зафиксировать получателя (модель + id) — чужие уведомления
 *     отсекает порт;
 *   — делегировать в write-порт.
 *
 * SQL/PostgreSQL-детали сюда не проникают — они в реализации порта.
 */
final readonly class DeleteNotificationAction
{
    public function __construct(
        private NotificationsWriteInterface $notifications,
    ) {}

    /**
     * @return int число реально удалённых уведомлений (0 или 1)
     */
    public function delete(string $notifiableType, int $notifiableId, string $notificationId): int
    {
        return $this->notifications->delete($notifiableType, $notifiableId, $notificationId);
    }
}
