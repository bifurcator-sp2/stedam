<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Notifications;

use App\Application\Scheduling\Ports\ScheduleNotificationPortInterface;
use App\Models\User;
use App\Notifications\Scheduling\ScheduleNotification;
use Illuminate\Support\Facades\Notification;

final class EloquentScheduleNotificationPort implements ScheduleNotificationPortInterface
{
    public function send(array $recipientIds, array $payload): void
    {
        if ($recipientIds === []) {
            return;
        }

        $users = User::query()
            ->whereIn('id', array_values(array_unique($recipientIds)))
            ->get();

        if ($users->isEmpty()) {
            return;
        }

        Notification::send($users, new ScheduleNotification($payload));
    }
}
