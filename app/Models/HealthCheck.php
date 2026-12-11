<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Health\Enums\HealthStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Один прогон health-проверки (append-only история).
 *
 * Пишется на каждый прогон, а не только на изменение статуса: это даёт
 * Grafana непрерывный временной ряд, а is_change помечает события.
 */
final class HealthCheck extends Model
{
    protected $table = 'health_checks';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => HealthStatus::class,
            'previous_status' => HealthStatus::class,
            'status_code' => 'integer',
            'previous_status_code' => 'integer',
            'is_change' => 'boolean',
            'context' => 'array',
            'labels' => 'array',
            'duration_ms' => 'integer',
            'checked_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
