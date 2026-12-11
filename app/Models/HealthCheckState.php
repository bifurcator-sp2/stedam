<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Health\Enums\HealthStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Текущее состояние проверки (одна строка на check_key).
 *
 * Нужна, чтобы не сканировать health_checks на каждый запрос «что сейчас»,
 * для /metrics и для порогов/cooldown.
 */
final class HealthCheckState extends Model
{
    protected $table = 'health_check_states';

    protected $primaryKey = 'check_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => HealthStatus::class,
            'previous_status' => HealthStatus::class,
            'status_code' => 'integer',
            'consecutive_failures' => 'integer',
            'consecutive_successes' => 'integer',
            'last_duration_ms' => 'integer',
            'context' => 'array',
            'labels' => 'array',
            'changed_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'last_notified_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
