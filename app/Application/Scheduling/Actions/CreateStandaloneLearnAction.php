<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\Learn\Ports\LessonRepositoryInterface;
use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Application\Scheduling\Exceptions\LessonNotAvailable;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use LogicException;

/**
 * Отдельное прохождение урока вне плана (docs/scheduler.md §2.5.7).
 *
 * Создаётся только в personal-домене самого ученика, без schedule_date,
 * в статусе created. Родитель и преподаватель такие learns не создают.
 */
final readonly class CreateStandaloneLearnAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private EnsurePersonalDomainAction $ensurePersonalDomain,
        private LearnSchedulePortInterface $learns,
        private LessonRepositoryInterface $lessons,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    public function execute(UserId $userId, int $lessonId): Learn
    {
        $lesson = new LessonId($lessonId);

        if (!$this->lessons->isPublished($lesson)) {
            throw LessonNotAvailable::forLesson($lessonId);
        }

        $personal = $this->domains->findPersonalByUser($userId)
            ?? $this->ensurePersonalDomain->execute($userId);
        $domainId = $personal->id()
            ?? throw new LogicException('Saved personal domain must have an id');

        $now = $this->clock->now();

        return $this->transaction->transactional(
            fn (): Learn => $this->learns->createStandalone(
                studentId: new LearnUserId($userId->value),
                lessonId: $lesson,
                personalDomainId: $domainId,
                now: $now,
            ),
        );
    }
}
