<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

/**
 * Оценка урока в ответе списка «актуальных уроков» (срез grades).
 *
 * Поля:
 *   — grade_id — id строки learn_grades;
 *   — learn_id — id прохождения (learns), к которому относится оценка
 *                (для перехода на /grade/{learn_id});
 *   — grade    — итоговая оценка, иначе предварительная, иначе null;
 *   — status   — человекочитаемое состояние («Оценено» / «Предворительно
 *                оценено» / «Ждет оценки»).
 */
final readonly class GradeSummary
{
    public function __construct(
        public int $gradeId,
        public int $learnId,
        public ?float $grade,
        public string $status,
    ) {}

    /**
     * @return array{grade_id: int, learn_id: int, grade: float|null, status: string}
     */
    public function toArray(): array
    {
        return [
            'grade_id' => $this->gradeId,
            'learn_id' => $this->learnId,
            'grade'    => $this->grade,
            'status'   => $this->status,
        ];
    }
}
