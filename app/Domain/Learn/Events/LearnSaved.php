<?php

declare(strict_types=1);

namespace App\Domain\Learn\Events;

use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Ученик сохранил ответы в своё прохождение (PATCH /learn/save).
 *
 * Служебное событие для push учителю: автора урока, если он является
 * учителем владельца прохождения. Доменный статус не меняет.
 */
final readonly class LearnSaved
{
    public function __construct(
        public LearnId $learnId,
        public LessonId $lessonId,
        public UserId $studentId,
    ) {}
}
