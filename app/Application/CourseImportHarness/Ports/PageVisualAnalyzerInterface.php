<?php

declare(strict_types=1);

namespace App\Application\CourseImportHarness\Ports;

use App\Application\CourseImportHarness\DTO\HarnessPageRequest;

/**
 * LLM-порт визуального анализа. Возвращает сырой JSON анализа; проверку,
 * кроп и санитизацию SVG делает PageVisualHarness.
 */
interface PageVisualAnalyzerInterface
{
    /**
     * @return array<string, mixed>
     */
    public function analyze(HarnessPageRequest $request): array;
}
