<?php

declare(strict_types=1);

namespace App\Application\Learn\Actions;

use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\DTOs\SaveCommentsData;
use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Application\Learn\Ports\LearnCommentWriterInterface;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\LearnTeacherRelationInterface;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnCommentsChanged;
use App\Domain\Learn\Exceptions\LearnNotFound;
use Illuminate\Support\Facades\Event;

/**
 * Учитель сохраняет штрихи-комментарии к ответам ученика без выставления
 * оценки (статус прохождения не меняется).
 *
 * Права строже, чем у GradeLearnAction:
 *   - смотрящий должен обладать правом оценки (canGrade);
 *   - он должен быть ПРЯМЫМ учителем владельца прохождения
 *     (user_relations: teacher → student, действующая связь), а не просто
 *     видеть прохождение через методиста/завуча;
 *   - прохождение должно быть уже начато: in_progress (учитель комментирует
 *     по ходу работы), done (проверяет работу) или graded (правит комментарии
 *     после оценки).
 *
 * Пишется в learns.grader_comment (JSONB).
 * Статус прохождения, grade/grader_user_id и learn_grades не трогаем.
 */
final readonly class SaveLearnCommentsAction
{
    public function __construct(
        private LearnRepositoryInterface $learns,
        private ContextResolverInterface $contextResolver,
        private LearnTeacherRelationInterface $teacherStudents,
        private LearnCommentWriterInterface $comments,
    ) {}

    public function __invoke(SaveCommentsData $data): Learn
    {
        $context = $this->contextResolver->resolve($data->viewerId);

        if (!$context->canGrade) {
            throw new LearnAccessDenied('You are not allowed to grade');
        }

        $learn = $this->learns->findByIdWithinScope(
            $data->learnId,
            $context->visibleUserIds(),
        );

        if ($learn === null) {
            throw new LearnNotFound("Learn {$data->learnId->value} not found");
        }

        if (!$this->teacherStudents->isTeacherOf($data->viewerId->value, $learn->userId()->value)) {
            throw new LearnAccessDenied('You are not the teacher of this student');
        }

        if (!in_array($learn->status(), [
            LearnStatus::InProgress,
            LearnStatus::Done,
            LearnStatus::Graded,
        ], true)) {
            throw new LearnAccessDenied('Comments are allowed only after the learn has been started');
        }

        $changed = $this->comments->replaceGraderComment($learn->id(), $data->comment);

        // Push ученику — только когда штрихи реально изменились: повторное
        // сохранение того же состояния не должно будить его браузер.
        // Событие слушает WebPush-контекст (см. WebPushServiceProvider).
        if ($changed) {
            Event::dispatch(new LearnCommentsChanged(
                learnId: $learn->id(),
                lessonId: $learn->lessonId(),
                studentId: $learn->userId(),
            ));
        }

        return $learn;
    }
}
