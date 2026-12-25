<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Вес урока для планирования. Урок без веса получает значение по умолчанию
 * (как taxonomies.weight в миграции/модели).
 */
final class LessonWeight
{
    public const float DEFAULT = 2.5;

    public static function resolve(?float $weight): float
    {
        if ($weight === null) {
            return self::DEFAULT;
        }

        if (!is_finite($weight) || $weight < 0.0) {
            throw new InvalidScheduleConstraint('Lesson weight must be a non-negative number');
        }

        return $weight;
    }
}
