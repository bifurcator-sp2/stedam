<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Notifications;

use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\ScheduleNotificationPortInterface;
use App\Application\Scheduling\Ports\StudentEnrollmentNotifierInterface;
use App\Application\Scheduling\Ports\UserDirectoryPortInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use Illuminate\Support\Facades\Log;

/**
 * Уведомления о записи ученика на курс в расписании.
 *
 * Два раздельных сообщения:
 *  - самостоятельная запись (actor === student) — «Вы добавили курс $course
 *    в свое расписание»;
 *  - запись другим пользователем — «Пользователь $user записал Вас $course».
 *
 * Тексты содержат токены `$course` и `$user`; их расшифровки лежат в
 * payload полями `course: {id, title}` и `user: {id, name}`. Доставка —
 * существующий ScheduleNotification (database) + браузерный push.
 */
final readonly class EloquentStudentEnrollmentNotifier implements StudentEnrollmentNotifierInterface
{
    public function __construct(
        private CourseCatalogPortInterface $catalog,
        private ScheduleNotificationPortInterface $notifications,
        private UserDirectoryPortInterface $users,
    ) {}

    public function studentEnrolled(
        PlaneSchedule $plan,
        UserId $studentId,
        UserId $actorId,
    ): void {
        $courseId = $plan->object()->objectId;
        $course = $this->catalog->course($courseId);

        $courseToken = $course?->token() ?? [
            'id' => $courseId,
            'title' => "Курс #{$courseId}",
        ];

        $base = [
            'course' => $courseToken,
            'plan_id' => $plan->id()?->value,
            'domain_id' => $plan->learnDomainId()->value,
        ];

        if ($actorId->equals($studentId)) {
            $payload = [
                'type' => 'CourseAddedToSchedule',
                'title' => 'Курс добавлен в расписание',
                'text' => 'Вы добавили курс $course в свое расписание',
                ...$base,
            ];
        } else {
            $actor = $this->users->token($actorId->value);

            if ($actor === null) {
                Log::warning('Student enrollment notification: actor not found', [
                    'planId' => $plan->id()?->value,
                    'studentId' => $studentId->value,
                    'actorId' => $actorId->value,
                ]);

                return;
            }

            $payload = [
                'type' => 'StudentEnrolled',
                'title' => 'Вы записаны на курс',
                'text' => 'Пользователь $user записал Вас $course',
                'user' => $actor,
                ...$base,
            ];
        }

        $this->notifications->send([$studentId->value], $payload);
    }
}
