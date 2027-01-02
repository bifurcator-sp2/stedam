<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LlmUsageStatus;
use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;

/**
 * Строка реестра трат модели: один вызов задачи, обратившейся к
 * OpenAI-совместимой модели.
 *
 * object/object_id — полиморфная привязка к доменному объекту
 * (например, learn_grade.id для pregrade). task — FQCN класса-задачи.
 */
class LlmUsage extends Model
{
    use UsesTimestamptz;

    /** Запись аудита неизменяема; started_at/ended_at уже есть. */
    public $timestamps = false;

    protected $fillable = [
        'provider',
        'model',
        'task',
        'object',
        'object_id',
        'spent_tokens',
        'prompt_tokens',
        'completion_tokens',
        'input_cost_usd',
        'output_cost_usd',
        'cost_usd',
        'input_price_usd_per_million',
        'output_price_usd_per_million',
        'spent_time_ms',
        'started_at',
        'ended_at',
        'status',
        'error',
        'meta',
    ];

    protected $casts = [
        'spent_tokens' => 'integer',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'input_cost_usd' => 'decimal:8',
        'output_cost_usd' => 'decimal:8',
        'cost_usd' => 'decimal:8',
        'input_price_usd_per_million' => 'decimal:6',
        'output_price_usd_per_million' => 'decimal:6',
        'spent_time_ms' => 'integer',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'status' => LlmUsageStatus::class,
        'meta' => 'array',
    ];
}
