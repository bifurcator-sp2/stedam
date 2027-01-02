<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

use App\Domain\CourseImport\ValueObjects\CourseImportSourceStats;

/**
 * Вход задачи оценки. В LLM уходят только статистика и вырезки, а не
 * полный документ: оценка должна быть дешёвой.
 */
final readonly class CourseImportEstimateRequest
{
    /**
     * @param  list<array{label: string, text: string}>  $snippets
     */
    public function __construct(
        public string $importId,
        public int $userId,
        public string $originalName,
        public string $format,
        public CourseImportSourceStats $stats,
        public array $snippets,
    ) {}
}
