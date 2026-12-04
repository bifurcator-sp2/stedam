<?php

declare(strict_types=1);

namespace App\Application\Course\DTOs;

/**
 * Предварительная оценка одного задания урока.
 *
 * Это элемент массива pre_grade_info из LearnGrade: одна запись на
 * блок-задание. Поля совпадают с тем, что отдаёт Learn и читает
 * GradeRender.vue (order / score / confidence / comment).
 *
 * score === null — задание не удалось проверить (error), оно не участвует
 * в средних. Шкала score/confidence — [0..1].
 */
final readonly class PreGradedAssignment
{
    public function __construct(
        public int $order,
        public ?float $score = null,
        public ?float $confidence = null,
        public string $comment = '',
        /** Сложность задания из снапшота; null/≤0 трактуется как вес 1. */
        public ?float $complexity = null,
    ) {}

    /**
     * Готова ли запись к учёту в средневзвешенной (нет ошибки проверки).
     */
    public function isUsable(): bool
    {
        return $this->score !== null;
    }

    /**
     * Вес задания: сложность, если она задана и > 0, иначе 1
     * (как в GradeRender.vue: невидимых заданий быть не должно).
     */
    public function weight(): float
    {
        return $this->complexity !== null && $this->complexity > 0
            ? $this->complexity
            : 1.0;
    }

    /**
     * Строка pre_grade_info в форме, которую читает фронт.
     *
     * @return array{order: int, score: float|null, confidence: float|null, comment: string}
     */
    public function toArray(): array
    {
        return [
            'order'      => $this->order,
            'score'      => $this->score,
            'confidence' => $this->confidence,
            'comment'    => $this->comment,
        ];
    }
}
