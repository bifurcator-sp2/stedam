<?php

declare(strict_types=1);

namespace App\Application\Health;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Переносит сырые прогоны health_checks в суточные агрегаты
 * health_checks_daily.
 *
 * Агрегация идёт по завершённым UTC-дням и идемпотентна: повторный прогон
 * за тот же день обновляет строку, а не создаёт дубль. Это позволяет
 * безопасно перезапускать команду и дозаполнять пропущенные дни.
 */
final class HealthDailyAggregator
{
    /**
     * Агрегирует один UTC-день.
     *
     * @return int количество строк health_checks_daily, записанных за день
     */
    public function aggregateDay(CarbonImmutable $day): int
    {
        $from = $day->startOfDay();
        $to = $from->addDay();

        $checks = DB::table('health_checks')
            ->where('checked_at', '>=', $from->toIso8601String())
            ->where('checked_at', '<', $to->toIso8601String())
            ->distinct()
            ->count('check_key');

        if ($checks === 0) {
            return 0;
        }

        DB::statement(<<<'SQL'
            INSERT INTO health_checks_daily (
                day,
                check_key,
                component,
                runs,
                ok_count,
                warning_count,
                critical_count,
                unknown_count,
                changes_count,
                avg_duration_ms,
                min_duration_ms,
                max_duration_ms,
                first_checked_at,
                last_checked_at,
                last_status,
                last_status_code,
                last_message,
                created_at,
                updated_at
            )
            SELECT
                CAST(? AS date),
                check_key,
                (ARRAY_AGG(component ORDER BY checked_at DESC, id DESC))[1],
                COUNT(*)::integer,
                COUNT(*) FILTER (WHERE status = 'ok')::integer,
                COUNT(*) FILTER (WHERE status = 'warning')::integer,
                COUNT(*) FILTER (WHERE status = 'critical')::integer,
                COUNT(*) FILTER (WHERE status = 'unknown')::integer,
                COUNT(*) FILTER (WHERE is_change)::integer,
                AVG(duration_ms)::integer,
                MIN(duration_ms)::integer,
                MAX(duration_ms)::integer,
                MIN(checked_at),
                MAX(checked_at),
                (ARRAY_AGG(status ORDER BY checked_at DESC, id DESC))[1],
                (ARRAY_AGG(status_code ORDER BY checked_at DESC, id DESC))[1],
                (ARRAY_AGG(message ORDER BY checked_at DESC, id DESC))[1],
                NOW(),
                NOW()
            FROM health_checks
            WHERE checked_at >= ? AND checked_at < ?
            GROUP BY check_key
            ON CONFLICT (check_key, day) DO UPDATE SET
                component = EXCLUDED.component,
                runs = EXCLUDED.runs,
                ok_count = EXCLUDED.ok_count,
                warning_count = EXCLUDED.warning_count,
                critical_count = EXCLUDED.critical_count,
                unknown_count = EXCLUDED.unknown_count,
                changes_count = EXCLUDED.changes_count,
                avg_duration_ms = EXCLUDED.avg_duration_ms,
                min_duration_ms = EXCLUDED.min_duration_ms,
                max_duration_ms = EXCLUDED.max_duration_ms,
                first_checked_at = EXCLUDED.first_checked_at,
                last_checked_at = EXCLUDED.last_checked_at,
                last_status = EXCLUDED.last_status,
                last_status_code = EXCLUDED.last_status_code,
                last_message = EXCLUDED.last_message,
                updated_at = NOW()
            SQL, [
            $from->toDateString(),
            $from->toIso8601String(),
            $to->toIso8601String(),
        ]);

        return $checks;
    }

    /**
     * @param  iterable<CarbonImmutable>  $days
     * @return array{days: int, rows: int}
     */
    public function aggregateDays(iterable $days): array
    {
        $dayCount = 0;
        $rowCount = 0;

        foreach ($days as $day) {
            $dayCount++;
            $rowCount += $this->aggregateDay($day);
        }

        return ['days' => $dayCount, 'rows' => $rowCount];
    }

    /**
     * Все завершённые UTC-дни, за которые в health_checks есть записи и
     * которых ещё нет в health_checks_daily.
     *
     * @return list<CarbonImmutable>
     */
    public function missingCompletedDays(?CarbonImmutable $before = null): array
    {
        $before ??= CarbonImmutable::today('UTC');

        $mainDays = DB::table('health_checks')
            ->where('checked_at', '<', $before->toIso8601String())
            ->selectRaw("DISTINCT (checked_at AT TIME ZONE 'UTC')::date AS day")
            ->orderBy('day')
            ->pluck('day')
            ->map(static fn (mixed $day): string => (string) $day)
            ->all();

        if ($mainDays === []) {
            return [];
        }

        $aggregatedDays = DB::table('health_checks_daily')
            ->where('day', '<', $before->toDateString())
            ->pluck('day')
            ->map(static fn (mixed $day): string => (string) $day)
            ->all();

        $missing = array_values(array_diff($mainDays, $aggregatedDays));

        return array_map(
            static fn (string $day): CarbonImmutable => CarbonImmutable::parse($day, 'UTC')->startOfDay(),
            $missing,
        );
    }

    public function earliestDay(): ?CarbonImmutable
    {
        $earliest = DB::table('health_checks')->min('checked_at');

        if ($earliest === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $earliest, 'UTC')->startOfDay();
    }
}
