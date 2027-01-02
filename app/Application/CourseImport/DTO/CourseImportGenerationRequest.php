<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

/**
 * Вход генерации одного чанка.
 *
 * availableImages — все картинки, на которые модель вправе сослаться в
 * blocks[].images: ID, страница, mime, описание, легенда и роль (например,
 * title_page для титульного листа). Для сканов это ассеты course_import_harness.
 * visionImages — то, что реально прикладывается к сообщению как image_url:
 * рендеры страниц, извлечённые картинки docx/html.
 * instructions — дополнительные указания пользователя, заданные при
 * согласовании оценки; передаются в каждый запрос генерации.
 */
final readonly class CourseImportGenerationRequest
{
    /**
     * @param  list<array{id: string, page: int|null, mime?: string, description?: string|null, legend?: string|null, role?: string|null}>  $availableImages
     * @param  list<CourseImportLlmImage>  $visionImages
     */
    public function __construct(
        public string $importId,
        public int $userId,
        public string $originalName,
        public string $format,
        public int $chunkIndex,
        public int $chunkCount,
        public string $chunkHtml,
        public array $availableImages,
        public array $visionImages,
        public ?string $previousLessonTitle = null,
        public string $previousTail = '',
        public ?string $instructions = null,
    ) {}
}
