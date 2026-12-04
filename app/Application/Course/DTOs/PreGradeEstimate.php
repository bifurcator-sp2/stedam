<?php

declare(strict_types=1);

namespace App\Application\Course\DTOs;

/**
 * Результат предварительной оценки урока по методике GradeRender.vue.
 *
 *  — score      — предварительная (средневзвешенная) оценка в шкале (0..1],
 *                 готовая к записи в learn_grades.pre_grade;
 *                 null — нет ни одного учтённого задания;
 *  — confidence — средневзвешенная уверенность в оценке (0..1],
 *                 готовая к записи в learn_grades.pre_grade_confidence;
 *                 null — нет учтённого задания с уверенностью;
 *  — rows       — строки для таблицы «Методика предварительного оценивания»;
 *  — totalWeight — Σвес учтённых заданий.
 *
 * Записи с ошибкой проверки (score === null) в расчёт не входят.
 */
final readonly class PreGradeEstimate
{
    /**
     * @param list<array{
     *     order: int,
     *     complexity: float|null,
     *     weight: float,
     *     score: float,
     *     contribution: float,
     *     share: float,
     *     confidence: float|null,
     *     comment: string,
     * }> $rows
     */
    public function __construct(
        public ?float $score,
        public ?float $confidence,
        public array $rows,
        public float $totalWeight,
    ) {}

    /**
     * Ответ в форме для представления/JSON.
     *
     * @return array{
     *     score: float|null,
     *     confidence: float|null,
     *     total_weight: float,
     *     rows: list<array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'score'        => $this->score,
            'confidence'   => $this->confidence,
            'total_weight' => $this->totalWeight,
            'rows'         => $this->rows,
        ];
    }
}
