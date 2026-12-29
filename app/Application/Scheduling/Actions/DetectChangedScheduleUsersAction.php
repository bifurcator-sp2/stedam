<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use DateTimeImmutable;

/**
 * Пользователи, которых нужно пересчитать после изменений расписания
 * (docs/scheduler.md §2.5.5).
 *
 * Источники изменений:
 *  - learn_domains с updated_at > since — берутся все активные планы домена;
 *  - plane_schedules (включая мягко удалённые) с updated_at > since.
 *
 * Для каждого затронутого плана возвращаются:
 *  - ученики с активной записью на этот план;
 *  - преподаватель из teacher_id этого плана.
 */
final readonly class DetectChangedScheduleUsersAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
    ) {}

    /**
     * @return list<UserId>
     */
    public function execute(DateTimeImmutable $since): array
    {
        /** @var array<int, PlaneSchedule> $plansById */
        $plansById = [];

        foreach ($this->domains->listUpdatedSince($since) as $domain) {
            $domainId = $domain->id();
            if ($domainId === null) {
                continue;
            }

            foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
                $planId = $plan->id()?->value;
                if ($planId !== null) {
                    $plansById[$planId] = $plan;
                }
            }
        }

        foreach ($this->plans->listUpdatedSince($since) as $plan) {
            $planId = $plan->id()?->value;
            if ($planId !== null) {
                $plansById[$planId] = $plan;
            }
        }

        /** @var array<int, UserId> $users */
        $users = [];

        foreach ($plansById as $plan) {
            $teacher = $plan->teacherId();
            if ($teacher !== null) {
                $users[$teacher->value] = $teacher;
            }

            $planId = $plan->id();
            if ($planId === null) {
                continue;
            }

            foreach ($this->enrollments->listActiveByPlan($planId) as $enrollment) {
                $student = $enrollment->userId();
                $users[$student->value] = $student;
            }
        }

        ksort($users);

        return array_values($users);
    }
}
