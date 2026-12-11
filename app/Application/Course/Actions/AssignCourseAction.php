<?php

declare(strict_types=1);

namespace App\Application\Course\Actions;

use App\Application\Course\Context\CourseViewerContext;
use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Application\Course\Ports\CourseAssignmentRepositoryInterface;
use App\Application\Course\Ports\CourseEnrollmentNotifierInterface;
use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\Course\Entities\CourseAssignment;
use App\Domain\Course\Exceptions\CourseAlreadyAssigned;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\UserId;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Назначить курс группе учеников (§12.1).
 *
 * Единственный сценарий — массовый: даже один ученик приходит списком.
 *
 * Шаги (внутри одной транзакции):
 *  1. Проверка прав смотрящего на назначение.
 *  2. Курс существует.
 *  3. Для каждого ученика: дубль пары (course, student) → CourseAlreadyAssigned.
 *  4. Сохранить все назначения.
 *  5. Уведомить каждого ученика («Преподаватель $user записал Вас на курс
 *     $course»); после коммита, через CourseEnrollmentNotifierInterface.
 *
 * Дубликат в списке обрабатывается как повторный вызов: пару (курс, ученик)
 * можно назначить один раз — повтор упирается в CourseAlreadyAssigned и
 * откатывает всю транзакцию (частичного назначения не бывает).
 *
 * Транзакция открывается ЗДЕСЬ, а не в контроллере: граница атомарности —
 * часть операции, а не деталь HTTP-слоя. Назначение НЕ создаёт прохождения
 * уроков и не шедулит их — запись на курс это только факт «ученику назначен
 * курс». Action не знает про Learn и не зависит от LearnPortInterface.
 */
final readonly class AssignCourseAction
{
    public function __construct(
        private CourseRepositoryInterface $courses,
        private CourseAssignmentRepositoryInterface $assignments,
        private TransactionManagerInterface $transaction,
        private CourseEnrollmentNotifierInterface $notifications,
    ) {}

    /**
     * @param list<UserId> $studentIds хотя бы один ученик
     * @return list<CourseAssignment> в порядке $studentIds
     *
     * @throws CourseNotFound
     * @throws CourseAccessDenied
     * @throws CourseAlreadyAssigned
     * @throws InvalidArgumentException пустой список учеников
     * @throws Throwable
     */
    public function execute(
        CourseViewerContext $viewer,
        CourseId $courseId,
        array $studentIds,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($studentIds === []) {
            throw new InvalidArgumentException('At least one student is required to assign a course');
        }

        return $this->transaction->transactional(
            function () use ($viewer, $courseId, $studentIds, $now): array {
                if (!$viewer->canAssign()) {
                    throw CourseAccessDenied::assign($courseId->value);
                }

                $viewerId = $viewer->userId()
                    ?? throw CourseAccessDenied::assign($courseId->value);

                // Курс должен существовать: иначе получим назначения на
                // несуществующем курсе.
                $course = $this->courses->findById($courseId)
                    ?? throw CourseNotFound::withId($courseId->value);

                $created = [];

                foreach ($studentIds as $studentId) {
                    if ($this->assignments->exists($courseId, $studentId)) {
                        throw CourseAlreadyAssigned::forPair($courseId->value, $studentId->value);
                    }

                    $created[] = $this->assignments->save(
                        CourseAssignment::create(
                            courseId: $courseId,
                            studentId: $studentId,
                            assignedBy: $viewerId,
                            now: $now ?? new DateTimeImmutable(),
                        ),
                    );
                }

                // Уведомления ставим после успешного сохранения всех
                // назначений: при конфликте/исключении транзакция откатится,
                // а ShouldQueueAfterCommit не выпустит сообщения наружу.
                // Явный токен $course фронт получит в payload (course: id+title).
                foreach ($created as $assignment) {
                    $this->notifications->assigned(
                        $course,
                        $assignment->studentId(),
                        $viewerId,
                    );
                }

                return $created;
            },
        );
    }
}
