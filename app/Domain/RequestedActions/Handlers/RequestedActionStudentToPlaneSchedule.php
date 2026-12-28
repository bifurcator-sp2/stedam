<?php

declare(strict_types=1);

namespace App\Domain\RequestedActions\Handlers;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\RequestedActions\Ports\RequestedActionVotesRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\StudentEnrollmentService;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\ValueObjects\UserId as LearnDomainUserId;
use App\Domain\RequestedActions\DTOs\RegisterApprovalOutcome;
use App\Domain\RequestedActions\Entities\RequestedAction;
use App\Domain\RequestedActions\Enums\ApprovalResult;
use App\Domain\RequestedActions\Enums\RequestedActionStatus;
use App\Domain\RequestedActions\Enums\VoteDecision;
use App\Domain\RequestedActions\Exceptions\AlreadyVotedException;
use App\Domain\RequestedActions\Exceptions\NotAConsumerException;
use App\Domain\RequestedActions\Exceptions\PlaneScheduleUnavailableException;
use App\Domain\RequestedActions\Exceptions\RequestedActionAlreadyExistsException;
use App\Domain\RequestedActions\Exceptions\RequestedActionDomainException;
use App\Domain\RequestedActions\Exceptions\RequestedActionFatalException;
use App\Domain\RequestedActions\Exceptions\StudentDeletedException;
use App\Domain\RequestedActions\Exceptions\TeacherDeletedException;
use App\Domain\RequestedActions\ValueObjects\QuorumSnapshot;
use App\Domain\RequestedActions\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Enums\RecipientRole;
use App\Models\User;
use App\Notifications\RequestedActions\RequestedActionNotification;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Обработчик «ученик просит преподавателя записать его на курс в расписании».
 *
 * Alias — `StudentToPlaneSchedule`. Инициатор — студент, аргумент
 * `plane_schedule_id`. Преподаватель (приёмщик) берётся из
 * `plane_schedules.teacher_id` (фолбэк — создатель плана `user_id`);
 * payload: `student_id`, `teacher_id`, `plane_schedule_id`, `course_id`,
 * `consumers = [teacher_id]`. Кворум — 1-of-1.
 *
 * `handle()`:
 *  - записывает ученика на экземпляр плана через существующий
 *    `StudentEnrollmentService` (создаёт `plane_schedules_users`, материализует
 *    learns и рассылает штатное уведомление о записи на курс);
 *  - если ученик ещё не является учеником преподавателя — создаёт связь
 *    `UserRelation(teacher → student, relation=teacher)`; после успешного
 *    выполнения по этой связи уходят те же done-уведомления, что и у
 *    `StudentToTeacher` («Вас приняли в ученики» / «У вас новый ученик»);
 *  - идемпотентен: повторный вызов при уже существующей записи/связи не
 *    создаёт дублей и не дублирует уведомления (уведомление о записи на курс
 *    отправляет сам `StudentEnrollmentService` только для новой записи).
 */
final readonly class RequestedActionStudentToPlaneSchedule implements RequestedActionHandler
{
    public const ALIAS = 'StudentToPlaneSchedule';

    public const RELATION_TEACHER = 'teacher';

    public function __construct(
        private RequestedActionVotesRepositoryInterface $votes,
        private Clock $clock,
        private DatabaseManager $db,
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private StudentEnrollmentService $enrollments,
    ) {}

    public function canGetRequestForm(array $arguments): bool
    {
        return (int) ($arguments['user_id'] ?? 0) > 0;
    }

    public function getRequestForm(array $arguments): array
    {
        $violations = $this->violationOfRequestCreation($arguments);

        if ($violations !== []) {
            throw $violations[0];
        }

        [$plan, $teacherId] = $this->loadRequestablePlan($this->planId($arguments));

        return $this->requestForm(
            'Вы действительно хотите запросить запись на курс у преподавателя $user?',
            $this->userRef($teacherId),
        );
    }

    public function violationOfRequestCreation(array $arguments): array
    {
        $studentId = (int) ($arguments['user_id'] ?? 0);
        $planId = $this->planId($arguments);

        try {
            [$plan, $teacherId] = $this->loadRequestablePlan($planId);
        } catch (RequestedActionDomainException $e) {
            return [$e];
        }

        if ($studentId <= 0) {
            return [];
        }

        if ($studentId === $teacherId) {
            return [new RequestedActionDomainException(
                'A teacher cannot request enrollment to their own plane schedule',
            )];
        }

        $hasActive = $this->db->connection()
            ->table('requested_actions')
            ->where('user_id', $studentId)
            ->where('handler', self::ALIAS)
            ->where('status', '!=', RequestedActionStatus::Rejected->value)
            ->where('status', '!=', RequestedActionStatus::Done->value)
            ->where('status', '!=', RequestedActionStatus::Error->value)
            ->where('payload->plane_schedule_id', $planId)
            ->exists();

        if (! $hasActive) {
            return [];
        }

        $teacherName = $this->displayNameOf($teacherId) ?? "#{$teacherId}";

        return [new RequestedActionAlreadyExistsException(
            userId: $teacherId,
            userName: $teacherName,
            message: 'Вы уже отправили запрос на запись на этот курс преподавателю $user. '
                .'Дождитесь ответа или отзовите его.',
        )];
    }

    public function registerUserRequest(array $arguments): ?array
    {
        if (empty($arguments['approve'])) {
            return null;
        }

        $studentId = (int) ($arguments['user_id'] ?? 0);
        $planId = $this->planId($arguments);

        if ($studentId <= 0) {
            throw new RequestedActionDomainException('student_id is required');
        }

        [$plan, $teacherId] = $this->loadRequestablePlan($planId);

        if ($studentId === $teacherId) {
            throw new RequestedActionDomainException(
                'A teacher cannot request enrollment to their own plane schedule',
            );
        }

        return [
            'student_id' => $studentId,
            'teacher_id' => $teacherId,
            'plane_schedule_id' => $planId,
            'course_id' => $plan->object()->objectId,
            'consumers' => [$teacherId],
        ];
    }

    public function sendRequestNotifications(RequestedAction $action): void
    {
        $this->notify(
            $this->getRequestNotificationConsumers($action),
            fn (UserId $consumer): array => $this->getRequestNotificationMessage($consumer, $action),
        );
    }

    /**
     * @return list<UserId>
     */
    public function getRequestNotificationConsumers(RequestedAction $action): array
    {
        return array_map(
            static fn (int $id): UserId => new UserId($id),
            $action->payload()->consumers(),
        );
    }

    public function getRequestNotificationMessage(UserId $consumer, RequestedAction $action): array
    {
        $student = $this->userRef($this->studentIdOf($action));

        return [
            'type' => 'request',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Запрос на запись на курс',
            'text' => 'Пользователь $user просит записать его на курс.',
            'user' => $student,
            'plane_schedule_id' => $this->planIdOf($action),
            'course' => $this->courseRef($action),
            'approve_url' => sprintf(
                'approve-action/form?action=%s&id=%d',
                self::ALIAS,
                $action->id()?->value ?? 0,
            ),
        ];
    }

    /**
     * @return list<string>
     */
    public function getNotificationChannels(UserId $consumer): array
    {
        return ['database'];
    }

    public function canGetApprovalForm(RequestedAction $action, UserId $responder, array $arguments): bool
    {
        return $action->isPending() && $action->payload()->isConsumer($responder->value);
    }

    public function getApprovalForm(RequestedAction $action, UserId $responder, array $arguments): array
    {
        if (! $action->payload()->isConsumer($responder->value)) {
            throw NotAConsumerException::forUser($responder->value, $action->id()?->value ?? 0);
        }

        $studentId = $this->studentIdOf($action);
        $name = $this->fullNameOf($studentId);

        return [
            'title' => ['type' => 'string', 'value' => 'Запись на курс.'],
            'text' => [
                'type' => 'string',
                'value' => $name === null
                    ? 'Вы действительно хотите записать ученика на курс?'
                    : "Вы действительно хотите записать на курс ученика {$name}?",
            ],
            'approve' => ['type' => 'boolean', 'value' => false],
            'course' => $this->courseRef($action),
        ];
    }

    public function registerApproval(
        RequestedAction $action,
        UserId $responder,
        array $arguments,
    ): RegisterApprovalOutcome {
        if ($action->status() !== RequestedActionStatus::Pending) {
            return new RegisterApprovalOutcome($action, ApprovalResult::CLOSED);
        }

        $actionId = $action->id()?->value ?? 0;

        if (! $action->payload()->isConsumer($responder->value)) {
            throw NotAConsumerException::forUser($responder->value, $actionId);
        }

        $decision = ! empty($arguments['approve'])
            ? VoteDecision::Accepted
            : VoteDecision::Declined;

        if (! $this->votes->record($action->ref(), $responder, $decision)) {
            throw AlreadyVotedException::forUser($responder->value, $actionId);
        }

        $total = count($action->payload()->consumers());
        $snapshot = $this->votes->snapshot($action->ref(), $total, $this->quorumSize($action));
        $now = $this->clock->now();

        if ($snapshot->isSatisfied() && $this->handleApproved($snapshot)) {
            return new RegisterApprovalOutcome($action->markApproved($now), ApprovalResult::ACCEPTED);
        }

        if ($snapshot->isImpossible()) {
            return new RegisterApprovalOutcome($this->reject($action), ApprovalResult::DECLINED);
        }

        return new RegisterApprovalOutcome($action, ApprovalResult::WAITING);
    }

    public function quorumSize(RequestedAction $action): int
    {
        return 1;
    }

    public function handleApproved(QuorumSnapshot $snapshot): bool
    {
        return true;
    }

    public function reject(RequestedAction $action): RequestedAction
    {
        return $action->reject($this->clock->now());
    }

    public function sendApprovalNotifications(RequestedAction $action): void
    {
        $this->notify(
            $this->initiator($action),
            fn (UserId $consumer): array => $this->getApprovedNotificationMessage($consumer, $action),
        );
    }

    public function getApprovedNotificationMessage(UserId $consumer, RequestedAction $action): array
    {
        $teacher = $this->userRef($this->teacherIdOf($action));

        return [
            'type' => 'approved',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Запрос принят',
            'text' => 'Преподаватель $user принял ваш запрос на запись.',
            'user' => $teacher,
            'plane_schedule_id' => $this->planIdOf($action),
            'course' => $this->courseRef($action),
        ];
    }

    public function sendRejectionNotifications(RequestedAction $action): void
    {
        $this->notify(
            $this->initiator($action),
            fn (UserId $consumer): array => $this->getRejectedNotificationMessage($consumer, $action),
        );
    }

    public function getRejectedNotificationMessage(UserId $consumer, RequestedAction $action): array
    {
        $teacher = $this->userRef($this->teacherIdOf($action));

        return [
            'type' => 'rejected',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Запрос отклонён',
            'text' => 'Преподаватель $user отклонил ваш запрос на запись.',
            'user' => $teacher,
            'plane_schedule_id' => $this->planIdOf($action),
            'course' => $this->courseRef($action),
        ];
    }

    public function sendDoneNotifications(RequestedAction $action): void
    {
        $this->notify(
            $this->bothSides($action),
            fn (UserId $consumer): array => $this->getDoneNotificationMessage($consumer, $action),
        );
    }

    public function getDoneNotificationMessage(UserId $consumer, RequestedAction $action): array
    {
        $studentId = $this->studentIdOf($action);
        $teacherId = $this->teacherIdOf($action);
        $relationByAction = $this->relationCreatedByAction($action, $teacherId, $studentId);

        if ($relationByAction) {
            // Та же пара сообщений, что у StudentToTeacher: связь
            // «преподаватель → ученик» создана этим запросом.
            $message = match ($this->recipientRole($action, $consumer)) {
                RecipientRole::Initiator => [
                    'title' => 'Вас приняли в ученики',
                    'text' => 'Теперь вы ученик $user.',
                    'user' => $this->userRef($teacherId),
                ],
                RecipientRole::Consumer => [
                    'title' => 'У вас новый ученик',
                    'text' => '$user стал вашим учеником.',
                    'user' => $this->userRef($studentId),
                ],
            };
        } else {
            // Пользователь уже был учеником — сообщаем только о записи на курс.
            $message = match ($this->recipientRole($action, $consumer)) {
                RecipientRole::Initiator => [
                    'title' => 'Вы записаны на курс',
                    'text' => 'Преподаватель $user записал вас на курс.',
                    'user' => $this->userRef($teacherId),
                ],
                RecipientRole::Consumer => [
                    'title' => 'Ученик записан на курс',
                    'text' => '$user записан на курс.',
                    'user' => $this->userRef($studentId),
                ],
            };
        }

        return [
            'type' => 'done',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'plane_schedule_id' => $this->planIdOf($action),
            'course' => $this->courseRef($action),
            ...$message,
        ];
    }

    public function sendErrorNotifications(RequestedAction $action): void
    {
        $this->notify(
            $this->bothSides($action),
            fn (UserId $consumer): array => $this->getErrorNotificationMessage($consumer, $action),
        );
    }

    public function getErrorNotificationMessage(UserId $consumer, RequestedAction $action): array
    {
        return [
            'type' => 'error',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Ошибка запроса',
            'text' => sprintf(
                'Запрос завершился ошибкой: %s',
                $action->errorCode() ?? 'unknown',
            ),
        ];
    }

    /**
     * @throws RequestedActionFatalException
     */
    public function handle(RequestedAction $action): void
    {
        $studentId = $this->studentIdOf($action);
        $teacherId = $this->teacherIdOf($action);
        $planId = $this->planIdOf($action);

        if ($studentId <= 0 || $teacherId <= 0 || $planId <= 0) {
            throw new RequestedActionFatalException(
                'Payload must contain student_id, teacher_id and plane_schedule_id',
            );
        }

        if (! $this->userExists($teacherId)) {
            throw TeacherDeletedException::withId($teacherId);
        }

        if (! $this->userExists($studentId)) {
            throw StudentDeletedException::withId($studentId);
        }

        try {
            [$plan] = $this->loadRequestablePlan($planId);
        } catch (RequestedActionDomainException $e) {
            throw PlaneScheduleUnavailableException::withId($planId, $e->getMessage());
        }

        $now = $this->clock->now();

        // Связь «преподаватель → ученик»: создаём только если её ещё нет.
        // Существующая более старая связь — нормальная ситуация (ученик уже
        // учится у преподавателя), а не ошибка идемпотентности.
        $existing = $this->db->connection()
            ->table('user_relations')
            ->where('parent_user_id', $teacherId)
            ->where('child_user_id', $studentId)
            ->where('relation', self::RELATION_TEACHER)
            ->first(['id', 'created_at']);

        if ($existing === null) {
            // Явно сохраняем микросекунды: query-builder теряет их у
            // DateTimeInterface, а по created_at ниже определяется, создана
            // ли связь этим запросом (а не существовала раньше).
            $createdAt = $now->format('Y-m-d H:i:s.uP');

            $this->db->connection()->table('user_relations')->insert([
                'parent_user_id' => $teacherId,
                'child_user_id' => $studentId,
                'relation' => self::RELATION_TEACHER,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        // Штатная запись на план: создаёт plane_schedules_users, материализует
        // learns и отправляет StudentEnrolled-уведомление только для новой записи.
        $this->enrollments->enroll(
            $plan,
            new LearnDomainUserId($studentId),
            new LearnDomainUserId($teacherId),
        );
    }

    /**
     * @return array{0: PlaneSchedule, 1: int, 2: int, 3: string}
     *
     * @throws RequestedActionDomainException
     */
    private function loadRequestablePlan(int $planId): array
    {
        $plan = $this->plans->findById(new PlaneScheduleId($planId));

        if ($plan === null || $plan->isDeleted()) {
            throw new RequestedActionDomainException("Plane schedule {$planId} not found");
        }

        if (! $plan->object()->isCourse()) {
            throw new RequestedActionDomainException('Only course plane schedules are supported');
        }

        $domain = $this->domains->findById($plan->learnDomainId());

        if ($domain === null || ! $domain->type()->isTeacherGroup()) {
            throw new RequestedActionDomainException(
                'Plane schedule must belong to a public teacher domain',
            );
        }

        $teacherId = $plan->teacherId()?->value ?? $plan->userId()->value;

        if ($teacherId <= 0 || ! $this->userExists($teacherId)) {
            throw new RequestedActionDomainException(
                "Teacher for plane schedule {$planId} is not available",
            );
        }

        $course = $this->db->connection()
            ->table('courses')
            ->where('id', $plan->object()->objectId)
            ->whereNull('deleted_at')
            ->first(['id', 'title']);

        if ($course === null) {
            throw new RequestedActionDomainException(
                "Course for plane schedule {$planId} not found",
            );
        }

        return [$plan, $teacherId, (int) $course->id, (string) $course->title];
    }

    private function userExists(int $userId): bool
    {
        return $this->db->connection()->table('users')->where('id', $userId)->exists();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function planId(array $arguments): int
    {
        $planId = (int) ($arguments['plane_schedule_id'] ?? 0);

        if ($planId <= 0) {
            throw new RequestedActionDomainException('plane_schedule_id is required');
        }

        return $planId;
    }

    /**
     * Была ли связь teacher→student создана этим агрегатом (а не существовала
     * до него). Нужна для выбора done-сообщения: о новом ученике или только
     * о записи на курс.
     */
    private function relationCreatedByAction(RequestedAction $action, int $teacherId, int $studentId): bool
    {
        $row = $this->db->connection()
            ->table('user_relations')
            ->where('parent_user_id', $teacherId)
            ->where('child_user_id', $studentId)
            ->where('relation', self::RELATION_TEACHER)
            ->first(['created_at']);

        if ($row === null) {
            return false;
        }

        $actionCreatedAt = $action->createdAt();

        if ($actionCreatedAt === null) {
            return false;
        }

        // Сравниваем с точностью до секунды: created_at связи мог быть
        // записан с усечением микросекунд в старых данных.
        return new DateTimeImmutable((string) $row->created_at)->getTimestamp()
            >= $actionCreatedAt->getTimestamp();
    }

    /**
     * @param  array{id: int, name: string}|null  $user
     * @return array<string, mixed>
     */
    private function requestForm(string $text, ?array $user = null): array
    {
        return [
            'title' => ['type' => 'string', 'value' => 'Запись на курс в расписании.'],
            'text' => ['type' => 'string', 'value' => $text],
            'approve' => ['type' => 'boolean', 'value' => false],
        ] + ($user === null ? [] : ['user' => $user]);
    }

    /**
     * Инициатор запроса.
     *
     * @return list<UserId>
     */
    private function initiator(RequestedAction $action): array
    {
        return [new UserId($this->studentIdOf($action))];
    }

    /**
     * Обе стороны действия: все приёмщики и инициатор.
     *
     * @return list<UserId>
     */
    private function bothSides(RequestedAction $action): array
    {
        $ids = $action->payload()->consumers();
        $ids[] = $action->userId()->value;
        $ids[] = $this->studentIdOf($action);

        return array_map(
            static fn (int $id): UserId => new UserId($id),
            array_values(array_unique($ids)),
        );
    }

    private function recipientRole(RequestedAction $action, UserId $consumer): RecipientRole
    {
        return $consumer->value === $action->userId()->value
            ? RecipientRole::Initiator
            : RecipientRole::Consumer;
    }

    private function studentIdOf(RequestedAction $action): int
    {
        return (int) $action->payload()->get('student_id', $action->userId()->value);
    }

    private function teacherIdOf(RequestedAction $action): int
    {
        $consumers = $action->payload()->consumers();

        return (int) $action->payload()->get('teacher_id', $consumers[0] ?? 0);
    }

    private function planIdOf(RequestedAction $action): int
    {
        return (int) $action->payload()->get('plane_schedule_id', 0);
    }

    /**
     * @return array{id: int, title: string}|null
     */
    private function courseRef(RequestedAction $action): ?array
    {
        $courseId = (int) $action->payload()->get('course_id', 0);

        if ($courseId <= 0) {
            return null;
        }

        $row = $this->db->connection()
            ->table('courses')
            ->where('id', $courseId)
            ->first(['id', 'title']);

        if ($row === null) {
            return ['id' => $courseId, 'title' => "Курс #{$courseId}"];
        }

        return ['id' => (int) $row->id, 'title' => (string) $row->title];
    }

    private function fullNameOf(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        $row = $this->db->connection()->table('users')
            ->leftJoin('user_data', 'user_data.user_id', '=', 'users.id')
            ->where('users.id', $userId)
            ->first(['users.name', 'user_data.first_name', 'user_data.last_name', 'user_data.middle_name']);

        if ($row === null) {
            return null;
        }

        $parts = array_filter([
            $row->last_name ?? null,
            $row->first_name ?? null,
            $row->middle_name ?? null,
        ]);

        return $parts !== [] ? implode(' ', $parts) : ((string) ($row->name ?? '') ?: null);
    }

    private function displayNameOf(int $userId): ?string
    {
        $fullName = $this->fullNameOf($userId);

        if ($fullName !== null) {
            return $fullName;
        }

        $name = $this->db->connection()->table('users')->where('id', $userId)->value('name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * @return array{id: int, name: string}
     */
    private function userRef(int $userId): array
    {
        return [
            'id' => $userId,
            'name' => $this->displayNameOf($userId) ?? "#{$userId}",
        ];
    }

    /**
     * @param  list<UserId>  $consumers
     * @param  callable(UserId): array<string, mixed>  $messageBuilder
     */
    private function notify(array $consumers, callable $messageBuilder): void
    {
        foreach ($consumers as $consumer) {
            $user = User::query()->find($consumer->value);

            if ($user === null) {
                continue;
            }

            $user->notify(new RequestedActionNotification(
                payload: $messageBuilder($consumer),
                via: $this->getNotificationChannels($consumer),
            ));
        }
    }
}
