<?php

declare(strict_types=1);

namespace App\Listeners\Learn;

use App\Domain\Learn\Events\LearnCommentsChanged;
use App\Infrastructure\WebPush\WebPushSender;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Браузерный push ученику, когда учитель реально изменил штрихи-комментарии
 * к доскам заданий его прохождения.
 *
 * Payload — служебный сигнал для SPA, а не человекочитаемое уведомление:
 *   type = "LessonCommentsChanged:<lesson_id>"
 * Фронт по нему сам решает, что обновить на открытой странице урока.
 *
 * В очередь, а не синхронно: save-comments может вызываться часто
 * (автосохранение штрихов), и HTTP-ответ учителя не должен ждать
 * push-сервисы браузеров.
 */
final class SendBrowserPushForLearnCommentsChanged implements ShouldQueue
{
    public const TYPE_PREFIX = 'LessonCommentsChanged:';

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(private WebPushSender $sender) {}

    public function handle(LearnCommentsChanged $event): void
    {
        $user = User::query()->find($event->studentId->value);

        if ($user === null) {
            return;
        }

        $subscriptions = $user->pushSubscriptions()->get();

        if ($subscriptions->isEmpty()) {
            return;
        }

        $type = self::TYPE_PREFIX.$event->lessonId->value;

        $this->sender->sendToSubscriptions($subscriptions, [
            'type' => $type,
            'title' => $type,
            'body' => $type,
            'data' => [
                'lesson_id' => $event->lessonId->value,
                'learn_id' => $event->learnId->value,
            ],
        ]);
    }
}
