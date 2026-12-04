<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Учитель сохраняет штрихи-комментарии к ответам, не выставляя оценку.
 */
final readonly class SaveCommentsData
{
    public function __construct(
        public LearnId $learnId,
        public UserId $viewerId,
        /**
         * Штрихи-комментарии преподавателя к ответам ученика
         * (пишутся в learns.grader_comment, JSONB).
         *
         * @var list<array<string, mixed>>
         */
        public array $comment = [],
    ) {}
}
