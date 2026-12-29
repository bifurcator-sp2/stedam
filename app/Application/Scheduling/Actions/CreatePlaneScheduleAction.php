<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\DomainRescheduler;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Scheduling\Services\ScheduleConflictMonitor;
use App\Application\Scheduling\Services\StudentEnrollmentService;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleDraft;
use DateTimeImmutable;

/**
 * Создание учебного плана в домене (docs/scheduler.md §2.3.2, §2.6).
 *
 * Права: personal — только владелец; group.teacher — владелец и его
 * начальники по цепочке. В personal-домене создание плана сразу записывает
 * владельца на курс (self-enrollment, §2.5.6).
 */
final readonly class CreatePlaneScheduleAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleRepositoryInterface $plans,
        private CourseCatalogPortInterface $catalog,
        private DomainAccessPortInterface $access,
        private DomainScheduleCalculator $calculator,
        private DomainRescheduler $rescheduler,
        private StudentEnrollmentService $enrollments,
        private ScheduleConflictMonitor $conflicts,
        private AnalyzeUserScheduleConflictsAction $conflictAnalysis,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    public function execute(
        UserId $actorId,
        LearnDomainId $domainId,
        PlanObject $object,
        DateTimeImmutable $dateFrom,
        ?PlanRules $rules = null,
        ?UserId $teacherId = null,
    ): PlaneSchedule {
        $domain = $this->domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($domainId->value);

        $resolvedTeacherId = $this->assertCanCreate($actorId, $domainId, $domain, $teacherId);

        if (!$object->isCourse()) {
            throw InvalidPlan::unsupportedObject($object->object);
        }

        $lessonIds = $this->catalog->publishedScheduledLessonIds($object->objectId);
        if ($lessonIds === null) {
            throw InvalidPlan::courseNotPlannable($object->objectId);
        }
        if ($lessonIds === []) {
            throw InvalidPlan::emptyCourse($object->objectId);
        }

        $rules ??= PlanRules::none();
        $durationHours = count($lessonIds);
        $now = $this->clock->now();

        // Платформенный курс: преподавателем плана становится автор курса
        // (в том числе в личном домене ученика). В личном домене ученик
        // указывает дату старта не раньше сегодняшнего дня (в часовом поясе
        // домена); сегодняшняя дата допустима даже если свободных слотов на
        // сегодня уже нет — план начнётся с ближайшего доступного слота.
        $course = $this->catalog->course($object->objectId);
        if ($course?->isPlatform() === true) {
            if ($domain->isPersonal()) {
                $timezone = $domain->timezone()->toDateTimeZone();
                $startDate = LocalDate::fromDateTime($dateFrom, $timezone);
                $today = LocalDate::fromDateTime($now, $timezone);

                if ($startDate->isBefore($today)) {
                    throw InvalidPlan::startDateInPast();
                }
            }

            $resolvedTeacherId = $course->userId() !== null
                ? new UserId($course->userId()->value)
                : null;
        }

        return $this->transaction->transactional(function () use (
            $domain,
            $domainId,
            $actorId,
            $resolvedTeacherId,
            $object,
            $dateFrom,
            $durationHours,
            $rules,
            $now,
        ): PlaneSchedule {
            $conflictsBefore = $this->conflicts->capture($domain);

            $draft = PlaneScheduleDraft::create(
                learnDomainId: $domainId,
                userId: $actorId,
                teacherId: $resolvedTeacherId,
                object: $object,
                dateFrom: $dateFrom,
                durationHours: $durationHours,
                rules: $rules,
            );

            $schedule = $this->calculator->planCandidate($domain, $draft);
            $dateTo = $schedule->dateTo();

            if ($this->plans->hasOverlap($domainId, $object, $dateFrom, $dateTo)) {
                throw InvalidPlan::overlappingSameObject(
                    $domainId->value,
                    $object->object,
                    $object->objectId,
                );
            }

            $plan = PlaneSchedule::create(
                userId: $actorId,
                teacherId: $resolvedTeacherId,
                dateFrom: $dateFrom,
                duration: $durationHours,
                dateTo: $dateTo,
                object: $object,
                learnDomainId: $domainId,
                rules: $rules,
                now: $now,
            );

            $saved = $this->plans->save($plan);

            // Personal-домен: самостоятельная запись владельца (self-enrollment).
            if ($domain->isPersonal()) {
                $this->enrollments->enroll(
                    $saved,
                    $actorId,
                    $actorId,
                    analyzeConflicts: false,
                );
            }

            // Ручные постановки и недельная ритмичность нового плана могут
            // сдвинуть автоматические вхождения существующих планов (ручные —
            // всегда, ритм — у неритмичных планов). Пересчитываем домен после
            // сохранения, чтобы date_to и уже созданные scheduled learns
            // существующих планов соответствовали новой раскладке.
            if (!$rules->manualSchedules()->isEmpty()
                || $rules->hasWeeklyRhythm()
                || $domain->rules()->periodical()->enabled
            ) {
                $this->rescheduler->reschedule($domain);
                $saved = $this->plans->findById($saved->id())
                    ?? throw PlaneScheduleNotFound::withId($saved->id()->value);
            }

            $this->conflicts->notifyNew($domain, $conflictsBefore);

            // Анализ — после финального перепланирования домена: только тогда
            // сохранённые в personal-домене конфликты соответствуют итогу.
            if ($domain->isPersonal()) {
                $this->conflictAnalysis->execute($domain->userId());
            }

            return $saved;
        });
    }

    private function assertCanCreate(
        UserId $actorId,
        LearnDomainId $domainId,
        LearnDomain $domain,
        ?UserId $teacherId,
    ): ?UserId {
        if ($domain->isPersonal()) {
            if (!$domain->userId()->equals($actorId)) {
                throw ScheduleAccessDenied::forDomain($domainId->value);
            }
            if ($teacherId !== null) {
                throw ScheduleAccessDenied::forAction('personal_plan_teacher');
            }

            return null;
        }

        if ($domain->isTeacherGroup()) {
            if (!$this->access->canManageOwnedDomain($actorId->value, $domain->userId()->value)) {
                throw ScheduleAccessDenied::forDomain($domainId->value);
            }
            if ($teacherId !== null && !$teacherId->equals($domain->userId())) {
                throw ScheduleAccessDenied::forAction('teacher_mismatch');
            }

            return $domain->userId();
        }

        throw DomainTypeUnavailable::forType($domain->type()->value);
    }
}
