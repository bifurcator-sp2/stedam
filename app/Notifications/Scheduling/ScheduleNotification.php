<?php

declare(strict_types=1);

namespace App\Notifications\Scheduling;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * In-app (database) уведомление о событии расписания.
 *
 * Браузерный push подхватывается стандартным слушателем NotificationSent
 * для канала database (docs/scheduler.md §2.5.5, §2.8).
 */
final class ScheduleNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(public readonly array $payload) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) ($this->payload['title'] ?? 'Расписание'))
            ->line((string) ($this->payload['text'] ?? ''));
    }
}
