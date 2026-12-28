<?php

declare(strict_types=1);

namespace App\Domain\RequestedActions\Handlers;

use App\Application\RequestedActions\Ports\RequestedActionVotesRepositoryInterface;
use App\Application\Shared\Clock;
use App\Domain\RequestedActions\DTOs\RegisterApprovalOutcome;
use App\Domain\RequestedActions\Entities\RequestedAction;
use App\Domain\RequestedActions\Enums\ApprovalResult;
use App\Domain\RequestedActions\Enums\RequestedActionStatus;
use App\Domain\RequestedActions\Enums\VoteDecision;
use App\Domain\RequestedActions\Exceptions\AlreadyTeacherOfStudentException;
use App\Domain\RequestedActions\Exceptions\AlreadyVotedException;
use App\Domain\RequestedActions\Exceptions\NotAConsumerException;
use App\Domain\RequestedActions\Exceptions\RequestedActionAlreadyExistsException;
use App\Domain\RequestedActions\Exceptions\RequestedActionDomainException;
use App\Domain\RequestedActions\Exceptions\RequestedActionFatalException;
use App\Domain\RequestedActions\Exceptions\StudentDeletedException;
use App\Domain\RequestedActions\Exceptions\TeacherDeletedException;
use App\Domain\RequestedActions\Exceptions\UserRelationAlreadyExistsException;
use App\Domain\RequestedActions\ValueObjects\QuorumSnapshot;
use App\Domain\RequestedActions\ValueObjects\UserId;
use App\Enums\RecipientRole;
use App\Models\User;
use App\Notifications\RequestedActions\RequestedActionNotification;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Обработчик «преподаватель приглашает ученика»: инициатор с ролью teacher
 * приглашает пользователя с ролью student стать его учеником.
 *
 * Alias — `TeacherInviteStudent`. Payload: `teacher_id` (инициатор),
 * `student_id` (приглашённый), обязательный `consumers = [student_id]`.
 * Кворум — 1-of-1: ответ приглашённого ученика сразу закрывает запрос.
 *
 * `handle()` создаёт направленную связь UserRelation
 * (parent_user_id = teacher, child_user_id = student, relation = 'teacher')
 * и идемпотентен по тем же правилам, что и StudentToTeacher:
 *  - связи нет → INSERT;
 *  - связь есть и создана не раньше агрегата → успех;
 *  - связь есть, но старше агрегата → FatalException.
 */
final readonly class RequestedActionTeacherInviteStudent implements RequestedActionHandler
{
    public const ALIAS = 'TeacherInviteStudent';

    public const RELATION_TEACHER = 'teacher';

    public const ROLE_TEACHER = 'teacher';

    public const ROLE_STUDENT = 'student';

    public function __construct(
        private RequestedActionVotesRepositoryInterface $votes,
        private Clock $clock,
        private DatabaseManager $db,
    ) {}

    public function canGetRequestForm(array $arguments): bool
    {
        $teacherId = (int) ($arguments['user_id'] ?? 0);

        return $teacherId > 0 && $this->hasRole($teacherId, self::ROLE_TEACHER);
    }

    public function getRequestForm(array $arguments): array
    {
        $studentId = $this->studentId($arguments);

        $violations = $this->violationOfRequestCreation($arguments);

        if ($violations !== []) {
            throw $violations[0];
        }

        return $this->requestForm(
            'Вы действительно хотите пригласить $user стать вашим учеником?',
            $this->userRef($studentId),
        );
    }

    public function violationOfRequestCreation(array $arguments): array
    {
        $teacherId = (int) ($arguments['user_id'] ?? 0);
        $studentId = $this->studentId($arguments);

        if ($teacherId <= 0) {
            return [new RequestedActionDomainException('Teacher id is required')];
        }

        if ($studentId === $teacherId) {
            return [new RequestedActionDomainException('A teacher cannot invite themselves')];
        }

        if (! $this->userExists($studentId)) {
            return [new RequestedActionDomainException("User {$studentId} not found")];
        }

        if (! $this->hasRole($studentId, self::ROLE_STUDENT)) {
            return [new RequestedActionDomainException("User {$studentId} is not a student")];
        }

        $studentName = $this->displayNameOf($studentId) ?? "#{$studentId}";

        // Уже ученик этого преподавателя — приглашение бессмысленно.
        if ($this->hasStudent($teacherId, $studentId)) {
            return [AlreadyTeacherOfStudentException::forStudent($studentId, $studentName)];
        }

        // Уже есть активное приглашение этого преподавателя этому ученику.
        $hasActive = $this->db->connection()
            ->table('requested_actions')
            ->where('user_id', $teacherId)
            ->where('handler', self::ALIAS)
            ->where('status', '!=', RequestedActionStatus::Rejected->value)
            ->where('status', '!=', RequestedActionStatus::Done->value)
            ->where('status', '!=', RequestedActionStatus::Error->value)
            ->where('payload->student_id', $studentId)
            ->exists();

        if ($hasActive) {
            return [new RequestedActionAlreadyExistsException(
                userId: $studentId,
                userName: $studentName,
                message: 'Вы уже пригласили $user стать вашим учеником. Дождитесь ответа.',
            )];
        }

        return [];
    }

    public function registerUserRequest(array $arguments): ?array
    {
        if (empty($arguments['approve'])) {
            return null;
        }

        $teacherId = (int) ($arguments['user_id'] ?? 0);
        $studentId = $this->studentId($arguments);

        if ($teacherId <= 0 || ! $this->hasRole($teacherId, self::ROLE_TEACHER)) {
            throw new RequestedActionDomainException('Only a teacher can invite a student');
        }

        if ($studentId === $teacherId) {
            throw new RequestedActionDomainException('A teacher cannot invite themselves');
        }

        if (! $this->userExists($studentId)) {
            throw new RequestedActionDomainException("User {$studentId} not found");
        }

        if (! $this->hasRole($studentId, self::ROLE_STUDENT)) {
            throw new RequestedActionDomainException("User {$studentId} is not a student");
        }

        if ($this->hasStudent($teacherId, $studentId)) {
            $studentName = $this->displayNameOf($studentId) ?? "#{$studentId}";

            throw AlreadyTeacherOfStudentException::forStudent($studentId, $studentName);
        }

        return [
            'teacher_id' => $teacherId,
            'student_id' => $studentId,
            'consumers' => [$studentId],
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
        // Приглашение адресовано ученику (одобряющему) — вторая сторона
        // выступает преподаватель-инициатор.
        $teacher = $this->userRef($this->teacherIdOf($action));

        return [
            'type' => 'request',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Приглашение учителя',
            'text' => 'Преподаватель $user приглашает вас стать его учеником.',
            'user' => $teacher,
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
        // Минимум — database (2.15 п.12). mail/push добавляются здесь.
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

        $teacher = $this->userRef($this->teacherIdOf($action));
        $name = $teacher['name'];

        return [
            'title' => ['type' => 'string', 'value' => 'Приглашение учителя.'],
            'text' => [
                'type' => 'string',
                'value' => $name === ''
                    ? 'Вы действительно хотите стать учеником преподавателя?'
                    : "Преподаватель {$name} приглашает вас стать его учеником.",
            ],
            'approve' => ['type' => 'boolean', 'value' => false],
            'user' => $teacher,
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
        // Уведомление идёт инициатору-преподавателю; $user — принявший
        // приглашение ученик (единственный приёмщик в MVP 1-of-1).
        $student = $this->userRef($this->approverId($action));

        return [
            'type' => 'approved',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Приглашение принято',
            'text' => 'Пользователь $user принял ваше приглашение.',
            'user' => $student,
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
        // Уведомление идёт инициатору-преподавателю; $user — отклонивший ученик.
        $student = $this->userRef($this->approverId($action));

        return [
            'type' => 'rejected',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
            'title' => 'Приглашение отклонено',
            'text' => 'Пользователь $user отклонил ваше приглашение.',
            'user' => $student,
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
        // Та же пара «ученик — преподаватель», но роли сторон зеркальны по
        // отношению к StudentToTeacher: инициатор — преподаватель, приёмщик —
        // ученик. `$user` — токен для фронта, подставляется ссылкой.
        $message = match ($this->recipientRole($action, $consumer)) {
            RecipientRole::Initiator => [
                'title' => 'У вас новый ученик',
                'text' => '$user стал вашим учеником.',
                'user' => $this->userRef($this->studentIdOf($action)),
            ],
            RecipientRole::Consumer => [
                'title' => 'Вы приняли приглашение',
                'text' => 'Теперь вы ученик $user.',
                'user' => $this->userRef($this->teacherIdOf($action)),
            ],
        };

        return [
            'type' => 'done',
            'requested_action_id' => $action->id()?->value,
            'recipient_role' => $this->recipientRole($action, $consumer)->value,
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
            'title' => 'Ошибка приглашения',
            'text' => sprintf(
                'Приглашение завершилось ошибкой: %s',
                $action->errorCode() ?? 'unknown',
            ),
        ];
    }

    public function handle(RequestedAction $action): void
    {
        $teacherId = $this->teacherIdOf($action);
        $studentId = $this->studentIdOf($action);

        if ($teacherId <= 0 || $studentId <= 0) {
            throw new RequestedActionFatalException(
                'Payload must contain teacher_id and student_id',
            );
        }

        if (! $this->userExists($teacherId)) {
            throw TeacherDeletedException::withId($teacherId);
        }

        if (! $this->userExists($studentId)) {
            throw StudentDeletedException::withId($studentId);
        }

        $existing = $this->db->connection()
            ->table('user_relations')
            ->where('parent_user_id', $teacherId)
            ->where('child_user_id', $studentId)
            ->where('relation', self::RELATION_TEACHER)
            ->first(['id', 'created_at']);

        if ($existing !== null) {
            // Идемпотентность (2.9): связь, созданная не раньше агрегата, —
            // результат этого же процесса (повторный вызов handle()).
            if ($action->createdAt() !== null
                && new DateTimeImmutable((string) $existing->created_at) < $action->createdAt()
            ) {
                throw UserRelationAlreadyExistsException::forPair($teacherId, $studentId);
            }

            return;
        }

        $now = $this->clock->now();

        $this->db->connection()->table('user_relations')->insert([
            'parent_user_id' => $teacherId,
            'child_user_id' => $studentId,
            'relation' => self::RELATION_TEACHER,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function userExists(int $userId): bool
    {
        return $this->db->connection()->table('users')->where('id', $userId)->exists();
    }

    private function hasRole(int $userId, string $role): bool
    {
        return $this->db->connection()
            ->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_id', $userId)
            ->where('model_has_roles.model_type', User::class)
            ->where('roles.name', $role)
            ->exists();
    }

    // === Внутренние помощники ===

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function studentId(array $arguments): int
    {
        $studentId = (int) ($arguments['student_id'] ?? 0);

        if ($studentId <= 0) {
            throw new RequestedActionDomainException('student_id is required');
        }

        return $studentId;
    }

    /**
     * Описание формы запроса. `user` — расшифровка токена `$user` из `text`
     * (как в текстах уведомлений).
     *
     * @param  array{id: int, name: string}  $user
     * @return array<string, mixed>
     */
    private function requestForm(string $text, array $user): array
    {
        return [
            'title' => ['type' => 'string', 'value' => 'Приглашение ученика.'],
            'text' => ['type' => 'string', 'value' => $text],
            'approve' => ['type' => 'boolean', 'value' => false],
            'user' => $user,
        ];
    }

    /**
     * Есть ли направленная связь «teacherId — преподаватель studentId».
     */
    private function hasStudent(int $teacherId, int $studentId): bool
    {
        return $this->db->connection()
            ->table('user_relations')
            ->where('parent_user_id', $teacherId)
            ->where('child_user_id', $studentId)
            ->where('relation', self::RELATION_TEACHER)
            ->exists();
    }

    /**
     * Полное имя (ФИО) пользователя по данным профиля.
     */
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

    /**
     * Имя пользователя для текста уведомления; для пользователя без профиля —
     * короткое имя.
     */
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
     * Инициатор запроса — преподаватель.
     *
     * @return list<UserId>
     */
    private function initiator(RequestedAction $action): array
    {
        return [new UserId($action->userId()->value)];
    }

    /**
     * Обе стороны действия: инициатор (преподаватель) и все приёмщики
     * (приглашённый ученик).
     *
     * @return list<UserId>
     */
    private function bothSides(RequestedAction $action): array
    {
        $ids = $action->payload()->consumers();
        $ids[] = $this->studentIdOf($action);
        $ids[] = $action->userId()->value;

        return array_map(
            static fn (int $id): UserId => new UserId($id),
            array_values(array_unique($ids)),
        );
    }

    /**
     * Сторона получателя уведомления. Инициатор — `requested_actions.user_id`
     * (преподаватель), все прочие получатели — приглашённые ученики.
     */
    private function recipientRole(RequestedAction $action, UserId $consumer): RecipientRole
    {
        return $consumer->value === $action->userId()->value
            ? RecipientRole::Initiator
            : RecipientRole::Consumer;
    }

    private function teacherIdOf(RequestedAction $action): int
    {
        return (int) $action->payload()->get('teacher_id', $action->userId()->value);
    }

    private function studentIdOf(RequestedAction $action): int
    {
        $consumers = $action->payload()->consumers();

        return (int) $action->payload()->get('student_id', $consumers[0] ?? 0);
    }

    /**
     * Id приглашённого ученика, принявшего/отклонившего приглашение.
     */
    private function approverId(RequestedAction $action): int
    {
        $consumers = $action->payload()->consumers();

        return (int) ($consumers[0] ?? $this->studentIdOf($action));
    }

    /**
     * Данные контрагента для фронта: токен `$user` в `text` подставляется
     * ссылкой «id — ФИО».
     *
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
     * Поставить уведомления в очередь. Ошибки доставки — забота queue:
     * сообщение уже поставлено, handler падать не должен (2.11).
     *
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
