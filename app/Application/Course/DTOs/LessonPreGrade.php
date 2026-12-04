<?php

declare(strict_types=1);

namespace App\Application\Course\DTOs;

/**
 * Предварительные оценки урока — вход методики предварительного оценивания.
 *
 * Это обёртка над pre_grade_info из LearnGrade: массив записей по
 * блок-заданиям (order / score / confidence / comment / complexity).
 * Строится из данных Learn; сама методика в БД не ходит.
 */
final readonly class LessonPreGrade
{
    /**
     * @param list<PreGradedAssignment> $assignments
     */
    public function __construct(public array $assignments) {}

    /**
     * Собрать из «сырого» pre_grade_info (как лежит в LearnGrade::pre_grade_info).
     *
     * Записи без валидного order пропускаются: без него не сопоставить
     * строку с заданием и построить таблицу.
     *
     * @param array<int|string, array<string, mixed>> $preGradeInfo
     */
    public static function fromArray(array $preGradeInfo): self
    {
        $assignments = [];

        foreach ($preGradeInfo as $item) {
            if (!is_array($item) || !isset($item['order']) || !is_numeric($item['order'])) {
                continue;
            }

            $assignments[] = new PreGradedAssignment(
                order: (int) $item['order'],
                score: self::floatOrNull($item['score'] ?? null),
                confidence: self::floatOrNull($item['confidence'] ?? null),
                comment: is_string($item['comment'] ?? null) ? $item['comment'] : '',
                complexity: self::floatOrNull($item['complexity'] ?? null),
            );
        }

        return new self($assignments);
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
