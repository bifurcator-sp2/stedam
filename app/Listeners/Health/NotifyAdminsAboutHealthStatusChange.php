<?php

declare(strict_types=1);

namespace App\Listeners\Health;

use App\Events\HealthStatusChanged;
use App\Models\HealthCheckState;
use App\Models\User;
use App\Notifications\Health\HealthAlertNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Превращает смену health-статуса в database-уведомления всем админам.
 *
 * Browser push для этих уведомлений отправляется существующим
 * WebPushServiceProvider (он слушает NotificationSent с channel=database).
 * Telegram-дубль — отдельный слушатель SendTelegramHealthAlert, чтобы не
 * дублировать сообщение на каждого админа.
 */
final class NotifyAdminsAboutHealthStatusChange
{
    public function handle(HealthStatusChanged $event): void
    {
        if (! $event->shouldNotify()) {
            return;
        }

        try {
            $admins = User::role('admin')->get();
        } catch (Throwable $e) {
            // Роль admin может отсутствовать на чистой установке — health
            // checker не должен из-за этого падать.
            Log::warning('Health alert: роль admin не найдена', [
                'check' => $event->checkKey,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($admins->isEmpty()) {
            Log::warning('Health alert: нет администраторов для уведомления', [
                'check' => $event->checkKey,
                'status' => $event->to->value,
            ]);

            return;
        }

        try {
            Notification::send($admins, new HealthAlertNotification($event));

            HealthCheckState::query()
                ->whereKey($event->checkKey)
                ->update(['last_notified_at' => now()]);
        } catch (Throwable $e) {
            Log::error('Health alert: не удалось отправить уведомление', [
                'check' => $event->checkKey,
                'status' => $event->to->value,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
