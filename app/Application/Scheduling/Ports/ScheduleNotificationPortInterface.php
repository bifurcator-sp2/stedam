<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

/**
 * Уведомления участников расписания (docs/scheduler.md §2.6, §2.8).
 *
 * Application передаёт получателей и готовый payload; инфраструктура
 * доставляет его существующими каналами (data-base уведомления + push).
 */
interface ScheduleNotificationPortInterface
{
    /**
     * @param list<int> $recipientIds
     * @param array<string, mixed> $payload
     */
    public function send(array $recipientIds, array $payload): void;
}
