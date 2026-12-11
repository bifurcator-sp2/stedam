<?php

declare(strict_types=1);

namespace App\Domain\Learn\Events;

use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Доменное событие: штрихи-комментарии учителя в Прохождении реально
 * изменились (не просто пересохранены те же данные).
 *
 * Несёт адресата — ученика-владельца прохождения, — чтобы подписчики
 * (браузерный push) не ходили за ним в БД повторно.
 */
final readonly class LearnCommentsChanged
{
    public function __construct(
        public LearnId $learnId,
        public LessonId $lessonId,
        public UserId $studentId,
    ) {}
}
