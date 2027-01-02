<?php

declare(strict_types=1);

namespace App\Application\AI\Services;

use App\Application\AI\DTO\LlmUsageRecord;
use App\Application\AI\DTO\ModelTaskContext;
use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Exceptions\LlmTimeoutException;
use App\Application\AI\Ports\LlmUsageRepositoryInterface;
use App\Enums\LlmUsageStatus;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Обёртка вокруг одного вызова задачи, использующей модель.
 *
 * Замеряет wall-time, собирает токены из UsageCollector и пишет ровно одну
 * строку в llm_usages на фактически отправленный запрос к модели — неважно,
 * завершился он успешно или исключением. Если задача упала до вызова модели,
 * строки нет. Ошибка записи в реестр не должна ронять основную задачу.
 */
final readonly class ModelTaskRunner
{
    public function __construct(
        private LlmUsageRepositoryInterface $usages,
        private LlmCostCalculator $costCalculator,
    ) {}

    /**
     * @template T
     *
     * @param  callable(UsageCollector): T  $work
     * @return T
     */
    public function run(ModelTaskContext $context, callable $work): mixed
    {
        $startedAt = now();
        $startedAtNs = hrtime(true);
        $usage = new UsageCollector;

        $status = LlmUsageStatus::Success;
        $error = null;

        try {
            return $work($usage);
        } catch (Throwable $e) {
            $status = $e instanceof LlmTimeoutException
                ? LlmUsageStatus::Timeout
                : LlmUsageStatus::Error;

            $error = $e->getMessage();

            throw $e;
        } finally {
            $endedAt = now();
            $spentTimeMs = max(0, (int) round((hrtime(true) - $startedAtNs) / 1_000_000));

            // Строка реестра — ровно на вызов модели. Если задача упала
            // до отправки запроса (например, на чтении PNG), писать нечего.
            if ($usage->attempted()) {
                try {
                    $model = $usage->model() ?? $context->model;
                    $cost = $this->costCalculator->calculate(
                        $context->provider,
                        $model,
                        $usage->promptTokens(),
                        $usage->completionTokens(),
                    );

                    $this->usages->record(new LlmUsageRecord(
                        provider: $context->provider,
                        model: $model,
                        task: $context->task,
                        spentTokens: $usage->totalTokens(),
                        promptTokens: $usage->promptTokens(),
                        completionTokens: $usage->completionTokens(),
                        spentTimeMs: $spentTimeMs,
                        startedAt: $startedAt,
                        endedAt: $endedAt,
                        status: $status,
                        object: $context->object,
                        objectId: $context->objectId,
                        error: $error,
                        meta: $context->meta,
                        inputCostUsd: $cost->input,
                        outputCostUsd: $cost->output,
                        totalCostUsd: $cost->total,
                        inputPriceUsdPerMillion: $cost->inputPerMillion,
                        outputPriceUsdPerMillion: $cost->outputPerMillion,
                    ));
                } catch (Throwable $recordError) {
                    Log::warning('Failed to record LLM usage', [
                        'task' => $context->task,
                        'provider' => $context->provider,
                        'model' => $context->model,
                        'error' => $recordError->getMessage(),
                    ]);
                }
            }
        }
    }
}
