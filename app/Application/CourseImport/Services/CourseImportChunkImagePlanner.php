<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportChunk;
use App\Application\CourseImport\DTO\CourseImportPreparedDocument;

/**
 * Решает, какие изображения приложить к конкретному вызову LLM.
 *
 * PDF: рендеры страниц (vision) — они содержат и формулы, и рисунки.
 * DOCX/HTML: сами извлечённые картинки (если они не слишком большие).
 * Картинки всё равно доступны модели по ID в тексте промпта, даже если
 * их байты не приложены.
 */
final class CourseImportChunkImagePlanner
{
    /**
     * @return array{embeddedImageIds: list<string>, pageNumbers: list<int>}
     */
    public function plan(CourseImportPreparedDocument $document, CourseImportChunk $chunk): array
    {
        $pagesAvailable = in_array($document->format, ['pdf', 'image'], true) && $document->pages !== [];
        $pageNumbers = [];
        $embeddedImageIds = [];

        if ($pagesAvailable) {
            foreach ($chunk->pageNumbers as $page) {
                if ($document->pageImage($page) !== null) {
                    $pageNumbers[] = $page;
                }
            }

            return ['embeddedImageIds' => [], 'pageNumbers' => array_values(array_unique($pageNumbers))];
        }

        if (! (bool) config('course_import.llm.generate.send_embedded_images', true)) {
            return ['embeddedImageIds' => [], 'pageNumbers' => []];
        }

        $maxImages = max(0, (int) config('course_import.images.llm_max_per_chunk', 6));
        $maxBytes = (int) config('course_import.images.llm_max_bytes', 5242880);

        foreach ($chunk->imageIds as $imageId) {
            if (count($embeddedImageIds) >= $maxImages) {
                break;
            }

            $image = $document->image($imageId);

            if ($image === null) {
                continue;
            }

            if ($image->bytes > $maxBytes) {
                continue;
            }

            $embeddedImageIds[] = $imageId;
        }

        return ['embeddedImageIds' => $embeddedImageIds, 'pageNumbers' => []];
    }
}
