<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\ScheduleOccurrenceCollector;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Enums\ScheduleConflictResource;
use App\Domain\Scheduling\Services\ScheduleConflictDetector;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;
use App\Domain\Scheduling\ValueObjects\TimeInterval;

/**
 * Предупреждения о пересечениях расписания (docs/scheduler.md §2.5.5, S8).
 *
 * История предупреждений не хранится: список вычисляется по запросу.
 * Пересечения не запрещают планирование и не отменяют создание learns.
 * Расчёт ограничен окном [сейчас, сейчас + месяц] и границами курсов.
 */
final readonly class DetectScheduleConflictsAction
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private LearnDomainRepositoryInterface $domains,
        private ScheduleOccurrenceCollector $occurrences,
        private ScheduleConflictDetector $detector,
        private Clock $clock,
    ) {}

    /**
     * Занятость ученика по всем его доменам и планам.
     *
     * @return list<ScheduleConflict>
     */
    public function forStudent(UserId $studentId): array
    {
        return $this->detectFor(
            ScheduleConflictResource::Student,
            $studentId->value,
            $this->plansForStudent($studentId),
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
        return $this->detectFor(
            ScheduleConflictResource::Teacher,
            $teacherId->value,
            $this->plansForTeacher($teacherId),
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

        $plans = [];

        foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
            $plans[$plan->id()?->value ?? 0] = $plan;
        }

        return $this->detectFor(
            ScheduleConflictResource::Domain,
            $domainId->value,
            $plans,
        );
    }

    /**
     * Все предупреждения по всем расписаниям, к которым пользователь имеет
     * отношение: ученик (активные записи), преподаватель (teacher_id и
     * собственный group.teacher-домен) и владелец personal-домена.
     *
     * Вхождения ученических и преподавательских планов передаются в детектор
     * одним набором, поэтому пересечения между ролями тоже находятся.
     *
     * @return list<ScheduleConflict>
     */
    public function forUser(UserId $userId): array
    {
        return $this->detectFor(
            ScheduleConflictResource::User,
            $userId->value,
            $this->plansForUser($userId),
        );
    }

    /**
     * Вхождения планов, уже ограниченные окном конфликтов
     * [сейчас, сейчас + месяц] и границами самих курсов.
     *
     * @param array<int, \App\Domain\Scheduling\Entities\PlaneSchedule> $plans
     * @return array<int, list<ScheduleOccurrence>> id плана => вхождения
     */
    public function occurrencesForPlans(array $plans): array
    {
        return $this->occurrences->byPlan(
            array_values($plans),
            $this->conflictWindow(),
        );
    }

    /**
     * @param list<ScheduleOccurrence> $occurrences
     * @return list<ScheduleConflict>
     */
    public function detectOccurrences(
        ScheduleConflictResource $resource,
        int $resourceId,
        array $occurrences,
    ): array {
        return $this->detector->detect($resource, $resourceId, $occurrences);
    }

    /**
     * @param array<int, \App\Domain\Scheduling\Entities\PlaneSchedule> $plans
     * @return list<ScheduleConflict>
     */
    private function detectFor(
        ScheduleConflictResource $resource,
        int $resourceId,
        array $plans,
    ): array {
        $occurrences = [];

        foreach ($this->occurrencesForPlans($plans) as $planOccurrences) {
            foreach ($planOccurrences as $occurrence) {
                $occurrences[] = $occurrence;
            }
        }

        return $this->detectOccurrences($resource, $resourceId, $occurrences);
    }

    private function conflictWindow(): TimeInterval
    {
        $from = $this->clock->now();

        return new TimeInterval($from, $from->modify('+1 month'));
    }

    /**
     * @return array<int, \App\Domain\Scheduling\Entities\PlaneSchedule>
     */
    public function plansForStudent(UserId $studentId): array
    {
        $plans = [];

        foreach ($this->enrollments->listActiveByUser($studentId) as $enrollment) {
            $plan = $this->plans->findById($enrollment->planeScheduleId());
            if ($plan !== null) {
                $plans[$plan->id()?->value ?? 0] = $plan;
            }
        }

        return $plans;
    }

    /**
     * @return array<int, \App\Domain\Scheduling\Entities\PlaneSchedule>
     */
    public function plansForTeacher(UserId $teacherId): array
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

        return $plans;
    }

    /**
     * @return array<int, \App\Domain\Scheduling\Entities\PlaneSchedule>
     */
    public function plansForUser(UserId $userId): array
    {
        $plans = $this->plansForStudent($userId) + $this->plansForTeacher($userId);

        $personal = $this->domains->findPersonalByUser($userId);
        if ($personal !== null && $personal->id() !== null) {
            foreach ($this->plans->listActiveByDomain($personal->id()) as $plan) {
                $plans[$plan->id()?->value ?? 0] = $plan;
            }
        }

        return $plans;
    }
}
