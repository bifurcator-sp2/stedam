<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

use App\Domain\Learn\ValueObjects\Grade;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Учитель оценивает прохождение своего ученика (done → graded).
 */
final readonly class GradeLearnData
{
    public function __construct(
        public LearnId $learnId,
        public UserId $viewerId,
        public Grade $grade,
        /**
         * Штрихи-комментарии преподавателя к ответам ученика
         * (пишутся в learns.grader_comment, JSONB).
         *
         * @var list<array<string, mixed>>
         */
        public array $comment = [],
        /**
         * Оценки преподавателя по каждому заданию урока
         * (пишутся в learn_grades.grade_info, JSONB). Структуру знает фронт,
         * Application сохраняет её как есть.
         *
         * @var array<string, mixed>|list<array<string, mixed>>
         */
        public array $gradeInfo = [],
    ) {}
}
