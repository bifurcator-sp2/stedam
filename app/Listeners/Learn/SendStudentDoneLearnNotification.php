<?php

declare(strict_types=1);

namespace App\Listeners\Learn;

use App\Application\Learn\Ports\LearnTeacherRelationInterface;
use App\Domain\Learn\Events\LearnDone;
use App\Models\Learn as LearnModel;
use App\Models\User;
use App\Notifications\Learn\StudentDoneLearnNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * DB-уведомление учителю, когда ученик отправил прохождение на проверку.
 *
 * Получатель — тот же, что и у push `learnDone`: автор урока
 * (learns.lesson_id → lessons.user_id), если он действующий прямой учитель
 * владельца прохождения. Если автор урока не учитель ученика — уведомление
 * не создаётся.
 *
 * Уведомление идёт в канал `database`, поэтому стандартный слушатель
 * NotificationSent автоматически отправляет по нему браузерный push
 * `NewNotifications`. Отдельный push `learnDone:<learn_id>` отправляет
 * SendBrowserPushForLearnStudentActivity — это два разных сигнала.
 */
final class SendStudentDoneLearnNotification implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        private LearnTeacherRelationInterface $teacherStudents,
    ) {}

    public function handle(LearnDone $event): void
    {
        $learn = LearnModel::query()
            ->with(['lesson', 'user.userData'])
            ->find($event->learnId->value);

        if ($learn === null || $learn->lesson === null || $learn->user === null) {
            return;
        }

        $teacherId = $learn->lesson->user_id;

        if ($teacherId === null) {
            return;
        }

        if (! $this->teacherStudents->isTeacherOf((int) $teacherId, (int) $learn->user_id)) {
            return;
        }

        $teacher = User::query()->find((int) $teacherId);

        if ($teacher === null) {
            return;
        }

        $teacher->notify(StudentDoneLearnNotification::forLearn(
            student: $learn->user,
            lesson: $learn->lesson,
            learnId: (int) $learn->id,
        ));
    }
}
