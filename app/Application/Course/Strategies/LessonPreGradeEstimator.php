<?php

declare(strict_types=1);

namespace App\Application\Course\Strategies;

use App\Application\Course\DTOs\LessonPreGrade;
use App\Application\Course\DTOs\PreGradeEstimate;

/**
 * Методика предварительного оценивания урока.
 *
 * Порт алгоритма computeWeightedGrade из GradeRender.vue (фронт):
 *  — учитываются только задания без ошибки проверки (score !== null);
 *  — w_i = complexity, при null/≤0 → 1 (чтобы задание не «исчезло»);
 *  — score  = Σ(score_i × w_i) / Σw_i, округление до сотых;
 *  — доля   = w_i / Σw_i;
 *  — уверенность = Σ(confidence_i × w_i) / Σw_i по весам тех же заданий —
 *    та же методика, что и score (при пустой уверенности — без неё).
 *
 * Шкала 0..1 (везде в оценках/сложностях оперируем нормированными
 * значениями).
 *
 * Итоговые score/confidence приводятся к допустимому для learn_grades
 * диапазону (0..1] — так же, как в MLpregrader::clamp01, чтобы записать в
 * pre_grade/pre_grade_confidence (CHECK: 0 < x <= 1).
 *
 * Stateless: в конструктор ничего не внедряется, состояние не хранится.
 * Отдельный класс — чтобы не дублировать расчёт в каждой стратегии
 * пройденности и иметь одну точку правды с фронтом.
 */
final readonly class LessonPreGradeEstimator
{
    /**
     * Минимальное положительное значение для записи в learn_grades
     * (совпадает с MLpregrader::clamp01).
     */
    private const MIN_PERSISTED = 0.01;

    public function estimate(LessonPreGrade $preGrade): PreGradeEstimate
    {
        $rows = [];
        $totalWeight = 0.0;
        $weightedScore = 0.0;
        $weightedConfidence = 0.0;
        $confidenceWeight = 0.0;

        foreach ($preGrade->assignments as $assignment) {
            if (!$assignment->isUsable()) {
                continue;
            }

            $weight = $assignment->weight();
            $score = self::normalize01((float) $assignment->score);

            $weightedScore += $score * $weight;
            $totalWeight += $weight;

            $confidence = $assignment->confidence !== null
                ? self::normalize01($assignment->confidence)
                : null;

            if ($confidence !== null) {
                $weightedConfidence += $confidence * $weight;
                $confidenceWeight += $weight;
            }

            // share заполняется ниже, когда известен Σw.
            $rows[] = [
                'order'        => $assignment->order,
                'complexity'   => $assignment->complexity,
                'weight'       => $weight,
                'score'        => $score,
                'contribution' => $score * $weight,
                'share'        => 0.0,
                'confidence'   => $confidence,
                'comment'      => $assignment->comment,
            ];
        }

        if ($totalWeight <= 0.0) {
            return new PreGradeEstimate(
                score: null,
                confidence: null,
                rows: [],
                totalWeight: 0.0,
            );
        }

        foreach ($rows as &$row) {
            $row['share'] = $row['weight'] / $totalWeight;
        }
        unset($row);

        // Итоги сразу в диапазоне записи (0..1] — что отдаём, то и пишем.
        $score = self::clampForPersist($weightedScore / $totalWeight);
        $confidence = $confidenceWeight > 0.0
            ? self::clampForPersist($weightedConfidence / $confidenceWeight, 4)
            : null;

        return new PreGradeEstimate(
            score: $score,
            confidence: $confidence,
            rows: $rows,
            totalWeight: $totalWeight,
        );
    }

    /**
     * Приведение к допустимому для learn_grades диапазону (0..1]:
     * как MLpregrader::clamp01 — не ниже 0.01, округление до $precision.
     */
    private static function clampForPersist(float $value, int $precision = 2): float
    {
        return max(self::MIN_PERSISTED, min(1.0, round(self::normalize01($value), $precision)));
    }

    /**
     * Ограничение в [0..1] без изменения дробной части.
     */
    private static function normalize01(float $value): float
    {
        return is_finite($value) ? min(1.0, max(0.0, $value)) : 0.0;
    }
}
