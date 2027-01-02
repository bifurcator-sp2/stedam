<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Llm;

use App\Application\AI\DTO\ModelTaskContext;
use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Services\ModelTaskRunner;
use App\Application\CourseImport\DTO\CourseImportInstructionFilterRequest;
use App\Application\CourseImport\Ports\CourseImportInstructionFilterInterface;
use App\Infrastructure\AI\LlmManager;

/**
 * LLM-адаптер семантического фильтра указаний. Вызов учитывается в
 * llm_usages отдельной задачей CourseImportInstructionsTask.
 */
final readonly class LlmCourseImportInstructionFilter implements CourseImportInstructionFilterInterface
{
    public function __construct(
        private LlmManager $llm,
        private ModelTaskRunner $tasks,
        private CourseImportInstructionsTask $task,
    ) {}

    public function filter(CourseImportInstructionFilterRequest $request): ?string
    {
        $model = $this->llm->forTask(
            (string) config('course_import.llm.tasks.instructions', 'courses_import.instructions'),
        );
        $maxTokens = (int) config('course_import.llm.instructions.max_tokens', 8192);
        $temperature = (float) config('course_import.llm.instructions.temperature', 0.0);

        $filtered = $this->tasks->run(
            new ModelTaskContext(
                task: CourseImportInstructionsTask::class,
                provider: $model->provider,
                model: $model->model,
                object: 'course_import',
                objectId: $request->importId,
                meta: [
                    'stage' => 'instructions_filter',
                    'chars' => mb_strlen($request->instructions),
                ],
            ),
            fn (UsageCollector $usage): ?string => $this->task->run(
                client: $model->driver,
                usage: $usage,
                request: $request,
                maxTokens: $maxTokens,
                temperature: $temperature,
            ),
        );

        if ($filtered === null) {
            return null;
        }

        $filtered = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $filtered) ?? $filtered;
        $filtered = trim($filtered);

        if ($filtered === '') {
            return null;
        }

        $maxChars = max(1, (int) config('course_import.instructions.max_chars', 2000));
        $limit = min(mb_strlen($request->instructions), $maxChars);

        return mb_substr($filtered, 0, max(1, $limit));
    }
}
