<?php

declare(strict_types=1);

namespace App\Domain\Learn\Events;

use App\Domain\Learn\ValueObjects\Grade;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Учитель выставил итоговую оценку за прохождение (done → graded).
 *
 * Служебное событие для уведомления ученику. Не заменяет
 * LearnStatusChanged — тот отвечает за аудит и пересчёт курсов.
 */
final readonly class LearnGraded
{
    public function __construct(
        public LearnId $learnId,
        public LessonId $lessonId,
        public UserId $studentId,
        public UserId $teacherId,
        public Grade $grade,
    ) {}
}
