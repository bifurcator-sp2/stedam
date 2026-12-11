<?php

declare(strict_types=1);

namespace App\Domain\Learn\Events;

use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Ученик отправил прохождение на проверку (POST /learns/{learn}/done).
 *
 * Служебное событие для push учителю: автору урока, если он является
 * учителем владельца прохождения. Не заменяет LearnStatusChanged —
 * тот отвечает за аудит и смежные контексты.
 */
final readonly class LearnDone
{
    public function __construct(
        public LearnId $learnId,
        public LessonId $lessonId,
        public UserId $studentId,
    ) {}
}
