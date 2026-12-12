<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Health\Enums\HealthStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Суточный агрегат по одному чекеру.
 *
 * health_checks хранит сырые прогоны за последние 30 дней, а эта таблица —
 * компактную историю за год: количество прогонов, распределение статусов,
 * длительности и последнее сообщение за UTC-день.
 */
final class HealthCheckDaily extends Model
{
    protected $table = 'health_checks_daily';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'runs' => 'integer',
            'ok_count' => 'integer',
            'warning_count' => 'integer',
            'critical_count' => 'integer',
            'unknown_count' => 'integer',
            'changes_count' => 'integer',
            'avg_duration_ms' => 'integer',
            'min_duration_ms' => 'integer',
            'max_duration_ms' => 'integer',
            'first_checked_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'last_status' => HealthStatus::class,
            'last_status_code' => 'integer',
        ];
    }
}
