<?php

declare(strict_types=1);

namespace App\Application\Learn\Actions;

use App\Application\Learn\Concerns\DrainsLearnEvents;
use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\DTOs\LearnSeed;
use App\Application\Learn\DTOs\StartLearnData;
use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Application\Learn\Exceptions\LessonNotFound;
use App\Application\Learn\Ports\LearnQuestionsBuilderInterface;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\LearnStartPolicyInterface;
use App\Application\Learn\Ports\LessonRepositoryInterface;
use App\Application\Learn\Ports\SnapshotResolverInterface;
use App\Application\Learn\Ports\StatusLoggerInterface;
use App\Application\Shared\Clock;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Shared\Exceptions\RedirectConflict;

/**
 * Начать прохождение уже выданного/запланированного урока.
 *
 * Ручное создание прохождения по любому опубликованному уроку отменено:
 * ученик может стартовать только существующий Learn (scheduled — занятие,
 * created без даты — задание плана, либо scheduled учителем) и только в
 * строгой последовательности курса. Проверку порядка и допуска выполняет
 * LearnStartPolicyInterface.
 */
final readonly class StartLearnAction
{
    use DrainsLearnEvents;

    public function __construct(
        private LearnRepositoryInterface $learns,
        private LessonRepositoryInterface $lessons,
        private SnapshotResolverInterface $snapshots,
        private LearnQuestionsBuilderInterface $questionsBuilder,
        private StatusLoggerInterface $statusLogger,
        private ContextResolverInterface $contextResolver,
        private Clock $clock,
        private LearnStartPolicyInterface $startPolicy,
    ) {}

    public function __invoke(StartLearnData $data): Learn
    {
        // 1. Право на прохождение — по контексту смотрящего.
        $context = $this->contextResolver->resolve($data->userId);
        if (!$context->canStart) {
            throw new LearnAccessDenied('You are not allowed to start a learn');
        }

        // 2. Урок существует и опубликован.
        if (!$this->lessons->isPublished($data->lessonId)) {
            throw new LessonNotFound(
                "Lesson {$data->lessonId->value} is not published"
            );
        }

        // 3. Урок уже отправлен на проверку (done, но ещё не graded) —
        //    новое прохождение не создаём, клиента уводим на страницу
        //    результата по id прохождения.
        $unfinishedLearnId = $this->learns->findIdOfUnfinishedLearn(
            $data->userId,
            $data->lessonId,
        );
        if ($unfinishedLearnId !== null) {
            throw new RedirectConflict(
                "/grade/{$unfinishedLearnId->value}",
                "Lesson {$data->lessonId->value} is awaiting grade",
            );
        }

        // 4. Прохождение должно уже существовать. Ручной старт нового Learn
        //    отменён: его выдаёт только план (или учитель расписанием).
        $existing = $data->planeScheduleId !== null || $data->learnDomainId !== null
            ? $this->learns->findActiveForPlan(
                $data->userId,
                $data->lessonId,
                $data->planeScheduleId,
                $data->learnDomainId,
            )
            : $this->learns->findActiveByUserAndLesson(
                $data->userId,
                $data->lessonId,
            );

        if ($existing === null) {
            throw new LearnAccessDenied(
                'Lesson is not scheduled. A learn must be issued by a study plan or scheduled by a teacher'
            );
        }

        // Уже идёт — повторный старт идемпотентен и не меняет ничего
        // (в т.ч. не перегенерирует questions).
        if ($existing->isInProgress()) {
            return $existing;
        }

        // 5. Допуск по расписанию и строгой последовательности курса.
        $this->startPolicy->assertCanStart($existing);

        // 6. Снапшот (Redis → S3 → генерация под lock) и уникальные задачи
        //    для этого learnId.
        $learnId = $existing->id()
            ?? throw new \LogicException('Existing learn must have an id');
        $now = $this->clock->now();

        $questions = $this->buildQuestions($data, $learnId);

        $existing->start(
            $this->snapshots->ensureFor($data->lessonId),
            $questions,
            $now,
        );

        $existing = $this->learns->save($existing);
        $this->drainLearnEvents($existing);

        return $existing;
    }

    private function buildQuestions(StartLearnData $data, LearnId $learnId): \App\Domain\Learn\ValueObjects\LearnQuestions
    {
        return $this->questionsBuilder->buildFor(
            new LearnSeed(userId: $data->userId, learnId: $learnId),
            $data->lessonId,
        );
    }
}
