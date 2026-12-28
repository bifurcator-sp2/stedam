<?php

declare(strict_types=1);

namespace App\Notifications\Learn;

use App\Models\Lesson;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Уведомление учителю: его ученик отправил прохождение урока на проверку.
 *
 * В `text` — токены `$user` (ученик) и `$lesson` (урок), а не готовые
 * подписи: фронт по ним рисует ссылки. Поэтому в payload есть расшифровки:
 *
 *   user     => {id, name}     — как в остальных уведомлениях с токеном $user;
 *   lesson   => {id, title}    — Lesson::token();
 *   learn_id => learns.id      — конкретное прохождение (для /grade/{id}).
 *
 * Канал — database (стандартный список уведомлений SPA); браузерный push
 * подхватывает его автоматически из события NotificationSent.
 */
final class StudentDoneLearnNotification extends Notification
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload,
    ) {}

    public static function forLearn(User $student, Lesson $lesson, int $learnId): self
    {
        return new self([
            'title' => 'Ученик завершил урок',
            'text' => 'Ваш ученик $user завершил работу над заданием по уроку $lesson',
            'user' => [
                'id' => (int) $student->id,
                'name' => $student->getFullName(),
            ],
            'lesson' => $lesson->token(),
            'learn_id' => $learnId,
        ]);
    }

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
            ->subject((string) ($this->payload['title'] ?? ''))
            ->line((string) ($this->payload['text'] ?? ''));
    }
}
