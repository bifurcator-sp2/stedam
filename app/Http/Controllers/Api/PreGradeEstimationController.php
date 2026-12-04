<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Course\DTOs\LessonPreGrade;
use App\Application\Course\Strategies\CompletionStrategyInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Расчёт предварительной (средневзвешенной) оценки урока.
 *
 * Тот же алгоритм, что в GradeRender.vue (computeWeightedGrade) и в
 * MLpregrader, вынесенный в LessonPreGradeEstimator. Нужен фронту, чтобы
 * показать таблицу «Методика предварительного оценивания» и итог на 0..5,
 * не дублируя расчёт в браузере.
 *
 * Только вычисления: ни курс, ни урок, ни pre_grade_info из БД не
 * читаются — вход приходит целиком в теле запроса. Права проверяет
 * auth:sanctum, домен — валидация полей.
 */
final readonly class PreGradeEstimationController
{
    public function __construct(private CompletionStrategyInterface $completion) {}

    /**
     * POST /api/courses/pre-grade-estimate
     *
     * body: {
     *   "assignments": [
     *     { "order": 1, "score": 0.8, "confidence": 0.9, "complexity": 3, "comment": "…" },
     *     { "order": 2, "score": null, "confidence": null, "complexity": 1 }
     *   ]
     * }
     *
     * Ответ 200 (JSON без округления float до int — JSON_PRESERVE_ZERO_FRACTION):
     * {
     *   "score": 0.8,               // (0..1], null — нет учтённых заданий
     *   "confidence": 0.9,          // (0..1], null — нет уверенности
     *   "total_weight": 4.0,
     *   "rows": [ { order, complexity, weight, score, contribution, share, confidence, comment } ]
     * }
     *
     * Локализованных подписей нет — фронт рисует таблицу сам.
     *
     * ── Как звать с фронта (GradeRender.vue) ─────────────────────────
     *
     * Базовый URL клиента уже содержит /api, поэтому путь — без него:
     *
     *   interface PreGradeEstimateResponse {
     *     score: number | null        // итог 0..1 → normalizeGradeToRuScale(v) даёт 0..5
     *     confidence: number | null   // средневзвешенная уверенность 0..1
     *     total_weight: number        // Σвес учтённых заданий
     *     rows: Array<{
     *       order: number
     *       complexity: number | null // сложность блока
     *       weight: number            // complexity (>0), иначе 1
     *       score: number             // оценка задания 0..1
     *       contribution: number      // score × weight
     *       share: number             // weight / total_weight
     *       confidence: number | null
     *       comment: string
     *     }>
     *   }
     *
     *   // preGradeData — записи из learn.grade.pre_grade_info:
     *   // { order, score, confidence, comment, complexity }
     *   const res = await api.post<PreGradeEstimateResponse>(
     *     '/courses/pre-grade-estimate',
     *     { assignments: preGradeData },
     *   )
     *
     * Если score === null — учтённых заданий нет: показывать «—» вместо
     * оценки, шкалу 0..5 считать не из чего. 422 — неверный формат входа
     * (order < 1, score/confidence вне 0..1, complexity < 0).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'assignments' => ['required', 'array', 'min:1'],
            'assignments.*' => ['required', 'array'],
            'assignments.*.order' => ['required', 'integer', 'min:1'],
            'assignments.*.score' => ['nullable', 'numeric', 'between:0,1'],
            'assignments.*.confidence' => ['nullable', 'numeric', 'between:0,1'],
            'assignments.*.complexity' => ['nullable', 'numeric', 'min:0'],
            'assignments.*.comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $estimate = $this->completion->preGradeEstimate(
            LessonPreGrade::fromArray($validated['assignments']),
        );

        return response()->json($estimate->toArray(), 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
