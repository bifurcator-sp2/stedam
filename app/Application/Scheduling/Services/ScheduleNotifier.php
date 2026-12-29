<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Ports\ScheduleNotificationPortInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use LogicException;

/**
 * Адресаты и payload уведомлений об изменении расписания
 * (docs/scheduler.md §2.5.5, §2.8, S6).
 *
 * Адресаты — ученики затронутых планов, их родители, преподаватель плана и
 * владелец домена. Дубликаты получателей схлопываются.
 */
final readonly class ScheduleNotifier
{
    public function __construct(
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private DomainAccessPortInterface $access,
        private ScheduleNotificationPortInterface $notifications,
    ) {}

    /**
     * @param list<PlaneSchedule> $plans затронутые планы домена
     */
    public function notifyScheduleChanged(LearnDomain $domain, array $plans): void
    {
        foreach ($plans as $plan) {
            $planId = $plan->id()
                ?? throw new LogicException('Saved plane schedule must have an id');

            $recipients = [];

            foreach ($this->enrollments->listActiveByPlan($planId) as $enrollment) {
                $studentId = $enrollment->userId()->value;
                $recipients[$studentId] = $studentId;

                foreach ($this->access->parentIdsOf($studentId) as $parentId) {
                    $recipients[$parentId] = $parentId;
                }
            }

            $teacherId = $plan->teacherId()?->value;
            if ($teacherId !== null) {
                $recipients[$teacherId] = $teacherId;
            }

            $ownerId = $domain->userId()->value;
            $recipients[$ownerId] = $ownerId;

            if ($recipients === []) {
                continue;
            }

            $this->notifications->send(
                array_values($recipients),
                [
                    'type' => 'PlaneScheduleChanged',
                    'title' => 'Расписание изменено',
                    'text' => 'Расписание курса в учебном плане обновлено.',
                    'domain_id' => $domain->id()?->value,
                    'plan_id' => $planId->value,
                    'course_id' => $plan->object()->objectId,
                    'date_from' => $plan->dateFrom()->format(DATE_ATOM),
                    'date_to' => $plan->dateTo()->format(DATE_ATOM),
                ],
            );
        }
    }

    /**
     * Уведомление о найденных пересечениях (docs/scheduler.md §2.5.5).
     *
     * @param list<int> $recipientIds
     * @param list<array<string, mixed>> $conflicts
     */
    public function notifyConflicts(array $recipientIds, array $conflicts): void
    {
        $this->notifyConflictPayload('ScheduleConflictsDetected', $recipientIds, $conflicts);
    }

    /**
     * Уведомление пользователю по итогам явного анализа расписания.
     *
     * Отдельный тип `ScheduleConflictsReport`: в `conflicts` лежит только
     * детализация (домен/курс/урок/время), без служебных полей монитора.
     *
     * @param list<array<string, mixed>> $conflicts
     */
    public function notifyConflictReport(int $recipientId, array $conflicts): void
    {
        $this->notifyConflictPayload('ScheduleConflictsReport', [$recipientId], $conflicts);
    }

    /**
     * @param list<int> $recipientIds
     * @param list<array<string, mixed>> $conflicts
     */
    private function notifyConflictPayload(
        string $type,
        array $recipientIds,
        array $conflicts,
    ): void {
        if ($recipientIds === [] || $conflicts === []) {
            return;
        }

        $this->notifications->send(
            array_values(array_unique($recipientIds)),
            [
                'type' => $type,
                'title' => __('scheduler.conflicts.notification_title'),
                'text' => __('scheduler.conflicts.notification_text', [
                    'count' => count($conflicts),
                ]),
                'conflicts' => $conflicts,
            ],
        );
    }
}
