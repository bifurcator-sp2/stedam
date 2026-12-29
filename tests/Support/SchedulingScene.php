<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Course\Strategies\AverageLessonGradesStrategy;
use App\Application\Course\Strategies\LessonCountCompletionStrategy;
use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\Scheduling\Actions\AnalyzeUserScheduleConflictsAction;
use App\Application\Scheduling\Actions\ChangePlanRulesAction;
use App\Application\Scheduling\Actions\DeletePlaneScheduleAction;
use App\Application\Scheduling\Actions\RecalculatePlanProgressAction;
use App\Application\Scheduling\Actions\CreatePlaneScheduleAction;
use App\Application\Scheduling\Actions\DetectScheduleConflictsAction;
use App\Application\Scheduling\Actions\EnrollStudentAction;
use App\Application\Scheduling\Actions\PlanDomainDayAction;
use App\Application\Scheduling\Actions\RemoveStudentAction;
use App\Application\Scheduling\Actions\SelfEnrollCourseAction;
use App\Application\Scheduling\Actions\ShiftPlaneStartAction;
use App\Application\Scheduling\Actions\UpdateScheduleRuleAction;
use App\Application\Scheduling\Queries\GetPlanProgressQuery;
use App\Application\Scheduling\Queries\GetScheduleMatrixQuery;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Application\Scheduling\Queries\GetScheduleSlotExplanationQuery;
use App\Application\Scheduling\Services\DomainRescheduler;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Scheduling\Services\ScheduleConflictMonitor;
use App\Application\Scheduling\Services\PlanProgressRecalculator;
use App\Application\Scheduling\Services\ScheduleNotifier;
use App\Application\Scheduling\Services\SequentialLessonMaterializer;
use App\Application\Scheduling\Services\ScheduleOccurrenceCollector;
use App\Application\Scheduling\Services\StudentEnrollmentService;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\ScheduleConflictDetector;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\Services\WorkingCalendar;
use App\Infrastructure\Scheduling\Notifications\EloquentStudentEnrollmentNotifier;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\Fakes\FakeCourseCatalog;
use Tests\Support\Fakes\FakeDomainAccessPort;
use Tests\Support\Fakes\FakeLearnProgressPort;
use Tests\Support\Fakes\FakeLearnSchedulePort;
use Tests\Support\Fakes\FakeLessonRepository;
use Tests\Support\Fakes\FakeLessonWeightPort;
use Tests\Support\Fakes\FakeScheduleNotificationPort;
use Tests\Support\Fakes\FakeTransactionManager;
use Tests\Support\Fakes\FakeUserDirectory;
use Tests\Support\Fakes\InMemoryLearnDomainRepository;
use Tests\Support\Fakes\InMemoryLessonReader;
use Tests\Support\Fakes\InMemoryPlaneScheduleRepository;
use Tests\Support\Fakes\InMemoryPlaneScheduleUserRepository;

/**
 * Сценарий тестов Application-слоя Scheduling: всё in-memory, без БД.
 */
final class SchedulingScene
{
    public FakeTransactionManager $transaction;

    public InMemoryLearnDomainRepository $domains;

    public FakeDomainAccessPort $access;

    public InMemoryPlaneScheduleRepository $plans;

    public InMemoryPlaneScheduleUserRepository $enrollments;

    public FakeCourseCatalog $catalog;

    public FakeLearnSchedulePort $learns;

    public FakeLearnProgressPort $learnProgress;

    public FakeLessonRepository $lessons;

    public InMemoryLessonReader $lessonReader;

    public FakeLessonWeightPort $lessonWeights;

    public FakeScheduleNotificationPort $notifications;

    public FakeUserDirectory $users;

    public EloquentStudentEnrollmentNotifier $enrollmentNotifications;

    public FrozenClock $clock;

    public WorkingCalendar $calendar;

    public SchedulePlanner $schedulePlanner;

    public CoursePlanner $coursePlanner;

    public DomainScheduleCalculator $calculator;

    public SequentialLessonMaterializer $materializer;

    public StudentEnrollmentService $enrollmentService;

    public DomainRescheduler $rescheduler;

    public ScheduleNotifier $notifier;

    public ScheduleConflictDetector $conflictDetector;

    public ScheduleOccurrenceCollector $occurrences;

    public DetectScheduleConflictsAction $detect;

    public AnalyzeUserScheduleConflictsAction $analyzeConflicts;

    public ScheduleConflictMonitor $conflicts;

    public PlanProgressRecalculator $progressCalculator;

    public EnsurePersonalDomainAction $ensurePersonal;

    public function __construct()
    {
        $this->transaction = new FakeTransactionManager();
        $this->domains = new InMemoryLearnDomainRepository();
        $this->access = new FakeDomainAccessPort();
        $this->plans = new InMemoryPlaneScheduleRepository();
        $this->enrollments = new InMemoryPlaneScheduleUserRepository();
        $this->catalog = new FakeCourseCatalog();
        $this->learns = new FakeLearnSchedulePort();
        $this->learnProgress = new FakeLearnProgressPort();
        $this->lessons = new FakeLessonRepository();
        $this->lessonReader = new InMemoryLessonReader();
        $this->lessonWeights = new FakeLessonWeightPort();
        $this->notifications = new FakeScheduleNotificationPort();
        $this->users = new FakeUserDirectory();
        $this->enrollmentNotifications = new EloquentStudentEnrollmentNotifier(
            $this->catalog,
            $this->notifications,
            $this->users,
        );
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-17 10:00:00 UTC'));

        $this->calendar = WorkingCalendar::default();
        $this->schedulePlanner = new SchedulePlanner($this->calendar);
        $this->coursePlanner = new CoursePlanner($this->schedulePlanner);
        $this->calculator = new DomainScheduleCalculator(
            $this->plans,
            $this->catalog,
            $this->coursePlanner,
            $this->lessonWeights,
        );

        $this->rescheduler = new DomainRescheduler(
            $this->plans,
            $this->calculator,
            $this->learns,
            $this->clock,
        );
        $this->notifier = new ScheduleNotifier(
            $this->enrollments,
            $this->access,
            $this->notifications,
        );
        $this->conflictDetector = new ScheduleConflictDetector();
        $this->occurrences = new ScheduleOccurrenceCollector(
            $this->domains,
            $this->calculator,
        );
        $this->progressCalculator = new PlanProgressRecalculator(
            $this->plans,
            $this->enrollments,
            $this->catalog,
            $this->learnProgress,
            new LessonCountCompletionStrategy(),
            new AverageLessonGradesStrategy(),
        );

        $this->detect = new DetectScheduleConflictsAction(
            $this->plans,
            $this->enrollments,
            $this->domains,
            $this->occurrences,
            $this->conflictDetector,
            $this->clock,
        );
        $this->conflicts = new ScheduleConflictMonitor(
            $this->detect,
            $this->plans,
            $this->enrollments,
            $this->domains,
            $this->access,
            $this->notifier,
        );

        $this->ensurePersonal = new EnsurePersonalDomainAction(
            $this->domains,
            $this->transaction,
            $this->clock,
        );

        $this->analyzeConflicts = new AnalyzeUserScheduleConflictsAction(
            $this->detect,
            $this->plans,
            $this->domains,
            $this->catalog,
            $this->lessonReader,
            $this->ensurePersonal,
            $this->notifier,
        );

        $this->materializer = new SequentialLessonMaterializer(
            $this->calculator,
            $this->catalog,
            $this->learns,
            $this->domains,
            $this->enrollments,
        );

        $this->enrollmentService = new StudentEnrollmentService(
            $this->enrollments,
            $this->materializer,
            $this->enrollmentNotifications,
            $this->clock,
            $this->analyzeConflicts,
        );
    }

    public function addPersonalDomain(
        int $ownerId,
        string $title = 'Личное обучение',
        string $timezone = 'Europe/Moscow',
    ): LearnDomain {
        $domain = $this->domains->add(LearnDomain::createPersonal(
            new UserId($ownerId),
            new DomainTitle($title),
            new Timezone($timezone),
            $this->clock->now(),
        ));


        return $domain;
    }

    public function addTeacherDomain(
        int $ownerId,
        string $title = 'Групповые занятия',
        string $timezone = 'Europe/Moscow',
    ): LearnDomain {
        $domain = $this->domains->add(LearnDomain::createTeacherGroup(
            new UserId($ownerId),
            new DomainTitle($title),
            new Timezone($timezone),
            $this->clock->now(),
        ));


        return $domain;
    }

    /**
     * @param list<int> $lessonIds
     * @param list<int> $assignmentLessonIds уроки-задания (kind=assignment)
     */
    public function addCourse(
        int $courseId,
        array $lessonIds,
        bool $published = true,
        bool $platform = false,
        ?int $userId = null,
        array $assignmentLessonIds = [],
    ): void {
        $this->catalog->addCourse(
            $courseId,
            $lessonIds,
            $published,
            $platform,
            $userId,
            $assignmentLessonIds,
        );
    }

    public function moscow(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Moscow'));
    }

    public function createPlanAction(): CreatePlaneScheduleAction
    {
        return new CreatePlaneScheduleAction(
            $this->domains,
            $this->plans,
            $this->catalog,
            $this->access,
            $this->calculator,
            $this->rescheduler,
            $this->enrollmentService,
            $this->conflicts,
            $this->analyzeConflicts,
            $this->transaction,
            $this->clock,
        );
    }

    public function selfEnrollAction(): SelfEnrollCourseAction
    {
        return new SelfEnrollCourseAction(
            $this->domains,
            $this->ensurePersonal,
            $this->createPlanAction(),
        );
    }

    public function enrollAction(): EnrollStudentAction
    {
        return new EnrollStudentAction(
            $this->plans,
            $this->domains,
            $this->access,
            $this->enrollmentService,
            $this->conflicts,
            $this->transaction,
        );
    }

    public function planDayAction(): PlanDomainDayAction
    {
        return new PlanDomainDayAction(
            $this->domains,
            $this->plans,
            $this->enrollments,
            $this->materializer,
            $this->transaction,
            $this->clock,
        );
    }

    public function shiftAction(): ShiftPlaneStartAction
    {
        return new ShiftPlaneStartAction(
            $this->plans,
            $this->domains,
            $this->access,
            $this->calculator,
            $this->rescheduler,
            $this->learns,
            $this->notifier,
            $this->conflicts,
            $this->analyzeConflicts,
            $this->transaction,
            $this->clock,
        );
    }

    public function changeRulesAction(): ChangePlanRulesAction
    {
        return new ChangePlanRulesAction(
            $this->plans,
            $this->domains,
            $this->access,
            $this->calculator,
            $this->rescheduler,
            $this->notifier,
            $this->conflicts,
            $this->analyzeConflicts,
            $this->transaction,
            $this->clock,
        );
    }

    public function updateRuleAction(): UpdateScheduleRuleAction
    {
        return new UpdateScheduleRuleAction(
            $this->domains,
            $this->plans,
            $this->access,
            $this->rescheduler,
            $this->notifier,
            $this->conflicts,
            $this->analyzeConflicts,
            $this->transaction,
            $this->clock,
        );
    }

    public function deletePlanAction(): DeletePlaneScheduleAction
    {
        return new DeletePlaneScheduleAction(
            $this->plans,
            $this->domains,
            $this->access,
            $this->learns,
            $this->analyzeConflicts,
            $this->transaction,
            $this->clock,
        );
    }

    public function recalculateProgressAction(): RecalculatePlanProgressAction
    {
        return new RecalculatePlanProgressAction(
            $this->progressCalculator,
            $this->enrollments,
            $this->clock,
        );
    }

    public function progressQuery(): GetPlanProgressQuery
    {
        return new GetPlanProgressQuery($this->recalculateProgressAction());
    }

    public function removeStudentAction(): RemoveStudentAction
    {
        return new RemoveStudentAction(
            $this->plans,
            $this->domains,
            $this->enrollments,
            $this->access,
            $this->learns,
            $this->analyzeConflicts,
            $this->transaction,
            $this->clock,
        );
    }

    public function detectAction(): DetectScheduleConflictsAction
    {
        return $this->detect;
    }

    public function matrixQuery(): GetScheduleMatrixQuery
    {
        return new GetScheduleMatrixQuery(
            $this->domains,
            $this->plans,
            $this->enrollments,
            $this->calculator,
        );
    }

    public function sandboxPreviewQuery(int $horizonDays = 730): GetScheduleSandboxPreviewQuery
    {
        return new GetScheduleSandboxPreviewQuery(
            $this->plans,
            $this->catalog,
            $this->calculator,
            $this->coursePlanner,
            $this->schedulePlanner,
            $horizonDays,
            366,
            null,
            $this->lessonWeights,
        );
    }

    public function slotExplanationQuery(): GetScheduleSlotExplanationQuery
    {
        return new GetScheduleSlotExplanationQuery($this->sandboxPreviewQuery());
    }

    /**
     * @return list<int>
     */
    public function learnLessonIds(): array
    {
        return array_map(
            static fn ($learn): int => $learn->lessonId()->value,
            $this->learns->all(),
        );
    }
}
