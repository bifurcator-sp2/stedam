<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Ports;

use App\Application\CourseImport\DTO\CourseImportEstimateRequest;
use App\Application\CourseImport\DTO\CourseImportGenerationRequest;

interface CourseImportLlmClientInterface
{
    /**
     * Провайдер/модель, которая будет использоваться для генерации курса.
     * Нужна, чтобы оценить стоимость основного прохода в долларах по
     * актуальному тарифу (без вызова модели).
     *
     * @return array{provider: string, model: string}
     */
    public function generationTarget(): array;

    /**
     * Возвращает необработанные (но прошедшие JSON-валидацию) числа оценки:
     * difficulty, difficulty_score, lessons_estimate, blocks_estimate,
     * output_tokens_estimate, minutes_estimate, notes.
     *
     * @return array<string, mixed>
     */
    public function estimate(CourseImportEstimateRequest $request): array;

    /**
     * Возвращает декодированный JSON генерации одного чанка:
     * { "lessons": [ { "title", "kind", "continues_previous", "blocks": [ ... ] } ],
     *   "comments": ["..."] }.
     *
     * @return array<string, mixed>
     */
    public function generate(CourseImportGenerationRequest $request): array;
}
