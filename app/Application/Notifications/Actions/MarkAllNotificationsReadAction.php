<?php

declare(strict_types=1);

namespace App\Application\Notifications\Actions;

use App\Application\Notifications\Ports\NotificationsWriteInterface;

/**
 * Отметка о прочтении всех уведомлений текущего получателя.
 *
 * Ответственность Action:
 *   — зафиксировать получателя (модель + id) — уведомления других
 *     получателей не затрагиваются;
 *   — делегировать в write-порт.
 *
 * SQL/PostgreSQL-детали сюда не проникают — они в реализации порта.
 */
final readonly class MarkAllNotificationsReadAction
{
    public function __construct(
        private NotificationsWriteInterface $notifications,
    ) {}

    /**
     * @return int число реально обновлённых уведомлений
     */
    public function markAllAsRead(string $notifiableType, int $notifiableId): int
    {
        return $this->notifications->markAllAsRead($notifiableType, $notifiableId);
    }
}
