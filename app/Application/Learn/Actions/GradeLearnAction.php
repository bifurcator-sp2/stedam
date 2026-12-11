<?php

declare(strict_types=1);

namespace App\Application\Learn\Actions;

use App\Application\Learn\Concerns\DrainsLearnEvents;
use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\DTOs\GradeLearnData;
use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Application\Learn\Ports\LearnCommentWriterInterface;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\StatusLoggerInterface;
use App\Application\Shared\Clock;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Events\LearnGraded;
use App\Domain\Learn\Exceptions\LearnNotFound;
use App\Enums\LearnGradeStatus;
use App\Models\LearnGrade;
use Illuminate\Support\Facades\Event;

/**
 * Учитель оценивает прохождение своего ученика (done → graded).
 *
 * graded_by = viewerId (ручная оценка). Автоматическая оценка системой
 * (graded_by = null) — отдельный механизм, здесь не реализуется.
 */
final readonly class GradeLearnAction
{
    use DrainsLearnEvents;

    public function __construct(
        private LearnRepositoryInterface $learns,
        private ContextResolverInterface $contextResolver,
        private StatusLoggerInterface $statusLogger,
        private Clock $clock,
        private LearnCommentWriterInterface $comments,
    ) {}

    public function __invoke(GradeLearnData $data): Learn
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

        // Нельзя оценивать себя (учитель-ученик мультироль и т.п.).
        if ($learn->userId()->equals($data->viewerId)) {
            throw new LearnAccessDenied('You cannot grade your own learn');
        }

        $learn->markGraded($data->grade, $data->viewerId, $this->clock->now());

        // События перехода (log + шина) до записи в БД: падение записи оценки
        // не должно лишать курсы уведомления, а подписчик не теряет аудит.
        $this->drainLearnEvents($learn);

        $learn = $this->learns->save($learn);

        // Итоговая оценка живёт в learn_grades (последнюю строку читают
        // листинги и адаптер курсов): фиксируем там оценку, оценившего
        // и оценки по заданиям (grade_info). Статус строки тоже переводим
        // в graded — иначе learn_grades.status остаётся pending/pre_graded.
        LearnGrade::query()->updateOrCreate(
            ['learn_id' => $learn->id()->value],
            [
                'status'         => LearnGradeStatus::Graded->value,
                'grade'          => $data->grade->value,
                'grader_user_id' => $data->viewerId->value,
            ],
        );

        // Оценки по заданиям — только если фронт их прислал,
        // чтобы не затереть ранее сохранённые.
        if ($data->gradeInfo !== []) {
            LearnGrade::query()
                ->where('learn_id', $learn->id()->value)
                ->update(['grade_info' => $data->gradeInfo]);
        }

        // Штрихи-комментарии к ответам — в learns.grader_comment.
        // Только если фронт их прислал, чтобы не затереть ранее сохранённые.
        if ($data->comment !== []) {
            $this->comments->replaceGraderComment($learn->id(), $data->comment);
        }

        // Уведомление ученику об отметке (DB + автоматический push).
        Event::dispatch(new LearnGraded(
            learnId: $learn->id(),
            lessonId: $learn->lessonId(),
            studentId: $learn->userId(),
            teacherId: $data->viewerId,
            grade: $data->grade,
        ));

        return $learn;
    }
}
