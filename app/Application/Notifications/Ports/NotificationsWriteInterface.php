<?php

declare(strict_types=1);

namespace App\Application\Notifications\Ports;

/**
 * Write-side стандартных (database) уведомлений Laravel для получателя.
 *
 * Реализация прячет физику таблицы `notifications`: проставление отметки
 * о прочтении (`read_at`).
 */
interface NotificationsWriteInterface
{
    /**
     * Пометить прочитанными уведомления получателя из переданного набора.
     *
     * Чужие id и несуществующие молча игнорируются; уже прочитанные не
     * перезаписываются. Возвращает число реально обновлённых строк.
     *
     * @param  list<string>  $ids
     */
    public function markAsRead(string $notifiableType, int $notifiableId, array $ids): int;

    /**
     * Пометить прочитанными все непрочитанные уведомления получателя.
     *
     * Уже прочитанные не перезаписываются. Возвращает число реально
     * обновлённых строк.
     */
    public function markAllAsRead(string $notifiableType, int $notifiableId): int;

    /**
     * Удалить одно уведомление получателя по id.
     *
     * Чужие и несуществующие id молча игнорируются. Возвращает число
     * реально удалённых строк (0 или 1).
     */
    public function delete(string $notifiableType, int $notifiableId, string $id): int;

    /**
     * Удалить все уведомления получателя.
     *
     * Уведомления других получателей не затрагиваются. Возвращает число
     * реально удалённых строк.
     */
    public function deleteAll(string $notifiableType, int $notifiableId): int;
}
