<?php

declare(strict_types=1);

namespace App\Notifications\Health;

use App\Events\HealthStatusChanged;
use Illuminate\Notifications\Notification;

/**
 * Database-уведомление админам о смене health-статуса.
 *
 * Позже в via() добавится telegram (bot_token/chat_ids уже в config/health.php),
 * сам event/checker при этом менять не придётся.
 */
final class HealthAlertNotification extends Notification
{
    public function __construct(private readonly HealthStatusChanged $event) {}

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
    public function toDatabase(object $notifiable): array
    {
        $recovery = $this->event->isRecovery();
        $level = $recovery ? 'info' : $this->event->to->value;
        $title = $recovery
            ? "Восстановление: {$this->event->component}"
            : "Health alert: {$this->event->component} — {$this->event->to->label()}";

        return [
            'title' => $title,
            'text' => $this->event->message,
            'level' => $level,
            'check' => $this->event->checkKey,
            'component' => $this->event->component,
            'from' => $this->event->from->value,
            'status' => $this->event->to->value,
            'status_code' => $this->event->to->code(),
            'context' => $this->event->context,
            'occurred_at' => $this->event->occurredAt->toIso8601String(),
            'url' => '/app/notifications',
        ];
    }
}
