<?php

declare(strict_types=1);

namespace App\Infrastructure\AI\Persistence;

use App\Application\AI\DTO\LlmUsageRecord;
use App\Application\AI\Ports\LlmUsageRepositoryInterface;
use App\Models\LlmUsage;

final readonly class EloquentLlmUsageRepository implements LlmUsageRepositoryInterface
{
    public function record(LlmUsageRecord $record): void
    {
        LlmUsage::query()->create([
            'provider' => $record->provider,
            'model' => $record->model,
            'task' => $record->task,
            'object' => $record->object,
            'object_id' => $record->objectId,
            'spent_tokens' => $record->spentTokens,
            'prompt_tokens' => $record->promptTokens,
            'completion_tokens' => $record->completionTokens,
            'input_cost_usd' => $record->inputCostUsd,
            'output_cost_usd' => $record->outputCostUsd,
            'cost_usd' => $record->totalCostUsd,
            'input_price_usd_per_million' => $record->inputPriceUsdPerMillion,
            'output_price_usd_per_million' => $record->outputPriceUsdPerMillion,
            'spent_time_ms' => $record->spentTimeMs,
            'started_at' => $record->startedAt,
            'ended_at' => $record->endedAt,
            'status' => $record->status->value,
            'error' => $record->error,
            'meta' => $record->meta,
        ]);
    }
}
