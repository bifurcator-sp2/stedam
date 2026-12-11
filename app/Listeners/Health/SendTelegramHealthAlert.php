<?php

declare(strict_types=1);

namespace App\Listeners\Health;

use App\Events\HealthStatusChanged;
use App\Infrastructure\Telegram\TelegramAlertSender;

/**
 * Дублирует health-алерт в Telegram.
 *
 * Отдельный слушатель, а не telegram-канал HealthAlertNotification: нотификация
 * отправляется каждому админу из БД, и канал на каждом получателе разослал бы
 * один и тот же текст в одни и те же chat_ids несколько раз. Здесь Telegram
 * получает ровно одно сообщение на событие.
 */
final readonly class SendTelegramHealthAlert
{
    public function __construct(private TelegramAlertSender $sender) {}

    public function handle(HealthStatusChanged $event): void
    {
        if (! $event->shouldNotify()) {
            return;
        }

        $this->sender->send($event);
    }
}
