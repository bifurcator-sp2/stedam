<?php

declare(strict_types=1);

namespace App\Notifications\Learn;

use App\Domain\Learn\ValueObjects\Grade;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Уведомление ученику: учитель выставил отметку за прохождение.
 *
 * В `text` — токены `$learn` (прохождение/урок) и `$user` (учитель):
 * фронт по ним рисует ссылки. В данных — расшифровки:
 *
 *   learn  => {id, lesson_id, title} — прохождение и название урока;
 *   user   => {id, name}             — учитель, выставивший оценку;
 *   grade  => 0.0…1.0                — оценка как хранится в learn_grades;
 *   learn_id => learns.id.
 *
 * Текст содержит токен `$grade`: фронт сам форматирует значение из
 * `data.grade` в нужную шкалу (например, 0.0…5.0).
 *
 * Канал — database; браузерный push подхватывает его автоматически
 * из события NotificationSent.
 */
final class StudentGradedLearnNotification extends Notification
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload,
    ) {}

    public static function forLearn(
        int $learnId,
        Lesson $lesson,
        User $teacher,
        Grade $grade,
    ): self {
        return new self([
            'title' => 'Вы получили отметку',
            'text' => 'Вы получили отметку $grade за $learn от преподавателя $user',
            'learn' => [
                'id' => $learnId,
                'lesson_id' => (int) $lesson->id,
                'title' => (string) $lesson->title,
            ],
            'user' => [
                'id' => (int) $teacher->id,
                'name' => $teacher->getFullName(),
            ],
            'grade' => $grade->value,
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
