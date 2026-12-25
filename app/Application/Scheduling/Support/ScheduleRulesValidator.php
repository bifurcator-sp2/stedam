<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Support;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;

/**
 * Дополнительные ограничения правил домена, которые не входят в разбор
 * формата v1 (ScheduleRules::fromArray) и проверяются при сохранении.
 *
 * Используется и для реального сохранения правил, и для черновика правил
 * в песочнице — чтобы песочница не принимала конфигурацию, которую нельзя
 * сохранить в домен.
 */
final class ScheduleRulesValidator
{
    public const int MAX_MINUTES_PER_DAY = 720;

    public static function assertAllowed(ScheduleRules $rules): void
    {
        $max = $rules->maxMinutesPerDay();

        if ($max !== null && $max > self::MAX_MINUTES_PER_DAY) {
            throw new InvalidScheduleConstraint(
                'max_minutes_per_day must not exceed 720 minutes',
            );
        }
    }
}
