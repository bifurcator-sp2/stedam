<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImportHarness\Llm;

use App\Application\AI\DTO\ModelTaskContext;
use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Services\ModelTaskRunner;
use App\Application\CourseImportHarness\DTO\HarnessPageRequest;
use App\Application\CourseImportHarness\Ports\PageVisualAnalyzerInterface;
use App\Infrastructure\AI\LlmManager;

/**
 * LLM-адаптер визуального этапа. Каждый вызов пишется в llm_usages с
 * task=PageVisualAnalysisTask и meta.stage=harness.
 */
final readonly class LlmPageVisualAnalyzer implements PageVisualAnalyzerInterface
{
    public function __construct(
        private LlmManager $llm,
        private ModelTaskRunner $tasks,
        private PageVisualAnalysisTask $task,
    ) {}

    public function analyze(HarnessPageRequest $request): array
    {
        $model = $this->llm->forTask((string) config('course_import.llm.tasks.harness', 'courses_import.harness'));
        $maxTokens = (int) config('course_import.llm.harness.max_tokens', 16384);
        $temperature = (float) config('course_import.llm.harness.temperature', 0.0);
        $repairAttempts = max(0, (int) config('course_import.llm.harness.repair_attempts', 1));

        return $this->tasks->run(
            new ModelTaskContext(
                task: PageVisualAnalysisTask::class,
                provider: $model->provider,
                model: $model->model,
                object: 'course_import',
                objectId: $request->importId,
                meta: ['stage' => 'harness', 'page' => $request->page],
            ),
            function (UsageCollector $usage) use ($model, $request, $maxTokens, $temperature, $repairAttempts): array {
                return $this->task->run(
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
