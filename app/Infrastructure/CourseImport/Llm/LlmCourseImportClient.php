<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Llm;

use App\Application\AI\DTO\ModelTaskContext;
use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Services\ModelTaskRunner;
use App\Application\CourseImport\DTO\CourseImportEstimateRequest;
use App\Application\CourseImport\DTO\CourseImportGenerationRequest;
use App\Application\CourseImport\Ports\CourseImportLlmClientInterface;
use App\Infrastructure\AI\LlmManager;

/**
 * LLM-клиент импорта. Провайдер/модель выбираются задачами
 * courses_import.estimate и courses_import.generate из config/ai.php;
 * каждый вызов пишется в llm_usages (object=course_import).
 */
final readonly class LlmCourseImportClient implements CourseImportLlmClientInterface
{
    public function __construct(
        private LlmManager $llm,
        private ModelTaskRunner $tasks,
        private CourseImportEstimateTask $estimateTask,
        private CourseImportGenerateTask $generateTask,
    ) {}

    public function generationTarget(): array
    {
        $model = $this->llm->forTask((string) config('course_import.llm.tasks.generate'));

        return [
            'provider' => $model->provider,
            'model' => $model->model,
        ];
    }

    public function estimate(CourseImportEstimateRequest $request): array
    {
        $model = $this->llm->forTask((string) config('course_import.llm.tasks.estimate'));
        $maxTokens = (int) config('course_import.llm.estimate.max_tokens', 1200);
        $temperature = (float) config('course_import.llm.estimate.temperature', 0.0);
        $repairAttempts = max(0, (int) config('course_import.llm.estimate.repair_attempts', 1));

        return $this->tasks->run(
            new ModelTaskContext(
                task: CourseImportEstimateTask::class,
                provider: $model->provider,
                model: $model->model,
                object: 'course_import',
                objectId: $request->importId,
                meta: ['stage' => 'estimate'],
            ),
            function (UsageCollector $usage) use ($model, $request, $maxTokens, $temperature, $repairAttempts): array {
                return $this->estimateTask->run(
                    client: $model->driver,
                    usage: $usage,
                    request: $request,
                    maxTokens: $maxTokens,
                    temperature: $temperature,
                    repairAttempts: $repairAttempts,
                );
            },
        );
    }

    public function generate(CourseImportGenerationRequest $request): array
    {
        $model = $this->llm->forTask((string) config('course_import.llm.tasks.generate'));
        $maxTokens = (int) config('course_import.llm.generate.max_tokens', 16384);
        $temperature = (float) config('course_import.llm.generate.temperature', 0.2);
        $repairAttempts = max(0, (int) config('course_import.llm.generate.repair_attempts', 1));

        return $this->tasks->run(
            new ModelTaskContext(
                task: CourseImportGenerateTask::class,
                provider: $model->provider,
                model: $model->model,
                object: 'course_import',
                objectId: $request->importId,
                meta: [
                    'stage' => 'generate',
                    'chunk_index' => $request->chunkIndex,
                    'chunk_count' => $request->chunkCount,
                ],
            ),
            function (UsageCollector $usage) use ($model, $request, $maxTokens, $temperature, $repairAttempts): array {
                return $this->generateTask->run(
                    client: $model->driver,
                    usage: $usage,
                    request: $request,
                    maxTokens: $maxTokens,
                    temperature: $temperature,
                    repairAttempts: $repairAttempts,
                );
            },
        );
    }
}
