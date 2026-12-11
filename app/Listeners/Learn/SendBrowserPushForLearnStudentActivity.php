<?php

declare(strict_types=1);

namespace App\Listeners\Learn;

use App\Application\Learn\Ports\LearnTeacherRelationInterface;
use App\Domain\Learn\Events\LearnDone;
use App\Domain\Learn\Events\LearnSaved;
use App\Infrastructure\WebPush\WebPushSender;
use App\Models\Learn as LearnModel;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Браузерный push учителю о действиях ученика с прохождением:
 *
 *   learnSaved:<learn_id> — PATCH /learn/save (ученик сохранил ответы);
 *   learnDone:<learn_id>  — POST /learns/{learn}/done (отправил на проверку).
 *
 * Получатель — автор урока (learns.lesson_id → lessons.user_id), но только
 * если он является учителем владельца прохождения (действующая связь
 * user_relations: teacher → student). Если автор урока не учитель этого
 * ученика, push не отправляется.
 *
 * Payload — служебный сигнал для SPA, а не человекочитаемое уведомление:
 * фронт по type сам решает, что обновить на странице проверки.
 */
final class SendBrowserPushForLearnStudentActivity implements ShouldQueue
{
    public const TYPE_SAVED = 'learnSaved:';

    public const TYPE_DONE = 'learnDone:';

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        private WebPushSender $sender,
        private LearnTeacherRelationInterface $teacherStudents,
    ) {}

    public function handle(LearnSaved|LearnDone $event): void
    {
        $teacherId = $this->teacherIdFor($event);

        if ($teacherId === null) {
            return;
        }

        $teacher = User::query()->find($teacherId);

        if ($teacher === null) {
            return;
        }

        $subscriptions = $teacher->pushSubscriptions()->get();

        if ($subscriptions->isEmpty()) {
            return;
        }

        $type = $this->typePrefix($event).$event->learnId->value;

        $this->sender->sendToSubscriptions($subscriptions, [
            'type' => $type,
            'title' => $type,
            'body' => $type,
            'data' => [
                'learn_id' => $event->learnId->value,
                'lesson_id' => $event->lessonId->value,
                'student_id' => $event->studentId->value,
            ],
        ]);
    }

    /**
     * Автор урока, если он прямой учитель ученика; иначе null.
     */
    private function teacherIdFor(LearnSaved|LearnDone $event): ?int
    {
        $learn = LearnModel::query()
            ->with('lesson')
            ->find($event->learnId->value);

        if ($learn === null) {
            return null;
        }

        $authorId = $learn->lesson?->user_id;

        if ($authorId === null) {
            return null;
        }

        if (! $this->teacherStudents->isTeacherOf((int) $authorId, $event->studentId->value)) {
            return null;
        }

        return (int) $authorId;
    }

    private function typePrefix(LearnSaved|LearnDone $event): string
    {
        return $event instanceof LearnSaved ? self::TYPE_SAVED : self::TYPE_DONE;
    }
}
