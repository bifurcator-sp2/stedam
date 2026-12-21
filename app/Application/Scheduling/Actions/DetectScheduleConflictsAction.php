<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\ScheduleOccurrenceCollector;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Enums\ScheduleConflictResource;
use App\Domain\Scheduling\Services\ScheduleConflictDetector;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;

/**
 * Предупреждения о пересечениях расписания (docs/scheduler.md §2.5.5, S8).
 *
 * История предупреждений не хранится: список вычисляется по запросу.
 * Пересечения не запрещают планирование и не отменяют создание learns.
 */
final readonly class DetectScheduleConflictsAction
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private LearnDomainRepositoryInterface $domains,
        private ScheduleOccurrenceCollector $occurrences,
        private ScheduleConflictDetector $detector,
    ) {}

    /**
     * Занятость ученика по всем его доменам и планам.
     *
     * @return list<ScheduleConflict>
     */
    public function forStudent(UserId $studentId): array
    {
        $plans = [];

        foreach ($this->enrollments->listActiveByUser($studentId) as $enrollment) {
            $plan = $this->plans->findById($enrollment->planeScheduleId());
            if ($plan !== null) {
                $plans[$plan->id()?->value ?? 0] = $plan;
            }
        }

        return $this->detector->detect(
            ScheduleConflictResource::Student,
            $studentId->value,
            $this->occurrences->forPlans(array_values($plans)),
        );
    }

    /**
     * Занятость преподавателя: все планы с его teacher_id и планы его
     * group.teacher-домена.
     *
     * @return list<ScheduleConflict>
     */
    public function forTeacher(UserId $teacherId): array
    {
        $plans = [];

        foreach ($this->plans->listActiveByTeacher($teacherId) as $plan) {
            $plans[$plan->id()?->value ?? 0] = $plan;
        }

        $domain = $this->domains->findTeacherGroupByUser($teacherId);
        if ($domain !== null && $domain->id() !== null) {
            foreach ($this->plans->listActiveByDomain($domain->id()) as $plan) {
                $plans[$plan->id()?->value ?? 0] = $plan;
            }
        }

        return $this->detector->detect(
            ScheduleConflictResource::Teacher,
            $teacherId->value,
            $this->occurrences->forPlans(array_values($plans)),
        );
    }

    /**
     * Аномалии пересечения слотов внутри одного домена.
     *
     * @return list<ScheduleConflict>
     */
    public function forDomain(LearnDomainId $domainId): array
    {
        $domain = $this->domains->findById($domainId);

        if ($domain === null) {
            return [];
        }

        return $this->detector->detect(
            ScheduleConflictResource::Domain,
            $domainId->value,
            $this->occurrences->forDomain($domain),
        );
    }

    /**
     * Все предупреждения для пользователя как ученика и как преподавателя.
     *
     * @return list<ScheduleConflict>
     */
    public function forUser(UserId $userId): array
    {
        return $this->detector->merge(
            $this->forStudent($userId),
            $this->forTeacher($userId),
        );
    }
}
