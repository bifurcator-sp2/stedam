<?php

declare(strict_types=1);

namespace App\Notifications\Courses;

use App\Domain\Course\Entities\Course;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Уведомление ученику об изменении его записи на курс.
 *
 * В `text` — не имена, а токены: `$user` (преподаватель, выполнивший
 * действие) и `$course` (курс). Фронт подставляет по ним ссылки. Поэтому
 * payload содержит расшифровки:
 *
 *   user   => {id, name}    — как в остальных уведомлениях RequestedAction;
 *   course => {id, title}   — расшифровка специальным методом courseToken().
 *
 * Канал — database (стандартный список уведомлений SPA); браузерный push
 * подхватывает его из события NotificationSent.
 *
 * ShouldQueueAfterCommit: действия вызываются внутри транзакции назначения,
 * уведомление должно уходить только после её коммита.
 */
final class CourseAssignmentNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $via
     */
    public function __construct(
        public readonly array $payload,
        public readonly array $via = ['database'],
    ) {}

    /**
     * «Преподаватель $user записал Вас на курс $course».
     */
    public static function assigned(Course $course, User $teacher): self
    {
        return self::make(
            course: $course,
            teacher: $teacher,
            title: 'Вы записаны на курс',
            text: 'Преподаватель $user записал Вас на курс $course.',
        );
    }

    /**
     * «Преподаватель $user снял Вас с курса $course».
     */
    public static function removed(Course $course, User $teacher): self
    {
        return self::make(
            course: $course,
            teacher: $teacher,
            title: 'Вы сняты с курса',
            text: 'Преподаватель $user снял Вас с курса $course.',
        );
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->via !== [] ? $this->via : ['database'];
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

    private static function make(Course $course, User $teacher, string $title, string $text): self
    {
        return new self(payload: [
            'title' => $title,
            'text' => $text,
            'user' => self::userToken($teacher),
            ...self::courseToken($course),
        ]);
    }

    /**
     * Расшифровка токена `$user`: {id, name}.
     *
     * @return array{id: int, name: string}
     */
    private static function userToken(User $teacher): array
    {
        return [
            'id' => (int) $teacher->id,
            'name' => $teacher->getFullName(),
        ];
    }

    /**
     * Специальный метод расшифровки токена `$course`.
     *
     * Подставляет в payload поле `course: {id, title}`, по которому фронт
     * рисует ссылку на курс. Одна точка правды для всех уведомлений о курсе —
     * `Course::token()`.
     *
     * @return array{course: array{id: int|null, title: string}}
     */
    private static function courseToken(Course $course): array
    {
        return ['course' => $course->token()];
    }
}
