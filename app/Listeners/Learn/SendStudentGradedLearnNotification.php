<?php

declare(strict_types=1);

namespace App\Listeners\Learn;

use App\Domain\Learn\Events\LearnGraded;
use App\Models\Learn as LearnModel;
use App\Models\User;
use App\Notifications\Learn\StudentGradedLearnNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * DB-уведомление ученику об итоговой оценке за прохождение.
 *
 * Слушатель на LearnGraded, который диспатчит GradeLearnAction после
 * успешной записи оценки. Учитель и ученик берутся из события/прохождения;
 * проверка прав уже выполнена в GradeLearnAction.
 *
 * Уведомление идёт в канал database; стандартный слушатель NotificationSent
 * автоматически отправляет по нему браузерный push NewNotifications.
 */
final class SendStudentGradedLearnNotification implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function handle(LearnGraded $event): void
    {
        $learn = LearnModel::query()
            ->with(['lesson', 'user.userData'])
            ->find($event->learnId->value);

        if ($learn === null || $learn->lesson === null || $learn->user === null) {
            return;
        }

        $teacher = User::query()
            ->with('userData')
            ->find($event->teacherId->value);

        if ($teacher === null) {
            return;
        }

        $learn->user->notify(StudentGradedLearnNotification::forLearn(
            learnId: (int) $learn->id,
            lesson: $learn->lesson,
            teacher: $teacher,
            grade: $event->grade,
        ));
    }
}
