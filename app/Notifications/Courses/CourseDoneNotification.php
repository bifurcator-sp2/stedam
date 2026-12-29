<?php

declare(strict_types=1);

namespace App\Notifications\Courses;

use App\Domain\Course\Entities\Course;
use App\Domain\LearningDomains\Entities\LearnDomain;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Уведомление ученику: он перевёл в done последний урок курса.
 *
 * В `text` — токены `$course` и `$domain`, а не готовые подписи: фронт
 * по ним рисует ссылки. Расшифровки лежат в payload:
 *
 *   course => {id, title} — Course::token();
 *   domain => {id, title} — домен обучения, в котором шёл курс.
 *
 * Каналы — все доступные пользователю: database (список уведомлений SPA),
 * mail и браузерный push (его автоматически отправляет слушатель
 * NotificationSent; метод toWebPush задаёт собственный push-тип CourseDone).
 */
final class CourseDoneNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload,
    ) {}

    public static function forCourse(Course $course, LearnDomain $domain): self
    {
        return self::forTokens($course->token(), $domain->token());
    }

    /**
     * @param  array{id: int|null, title: string}  $course
     * @param  array{id: int|null, title: string}  $domain
     */
    public static function forTokens(array $course, array $domain): self
    {
        return new self([
            'title' => 'Курс пройден',
            'text' => 'Вы прошли курс $course в домене $domain',
            'course' => $course,
            'domain' => $domain,
        ]);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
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
            ->subject((string) ($this->payload['title'] ?? 'Курс пройден'))
            ->line($this->renderText());
    }

    /**
     * Браузерный push с собственным типом CourseDone.
     *
     * Хук слушателя NotificationSent использует этот payload вместо
     * стандартного NewNotifications. data — тот же payload уведомления,
     * поэтому фронт получает $course и $domain и может построить ссылки.
     *
     * @return array<string, mixed>
     */
    public function toWebPush(object $notifiable): array
    {
        return [
            'type' => 'CourseDone',
            'title' => (string) ($this->payload['title'] ?? 'Курс пройден'),
            'body' => $this->renderText(),
            'data' => $this->payload,
        ];
    }

    /**
     * Текст для каналов, которые не умеют подставлять токены (mail/push).
     */
    private function renderText(): string
    {
        $course = is_array($this->payload['course'] ?? null) ? $this->payload['course'] : [];
        $domain = is_array($this->payload['domain'] ?? null) ? $this->payload['domain'] : [];

        return strtr((string) ($this->payload['text'] ?? ''), [
            '$course' => (string) ($course['title'] ?? ''),
            '$domain' => (string) ($domain['title'] ?? ''),
        ]);
    }
}
