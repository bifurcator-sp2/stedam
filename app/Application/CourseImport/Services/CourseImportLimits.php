<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportChunk;
use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;

/**
 * Единые ограничения размера/объёма для этапов оценки и генерации.
 */
final class CourseImportLimits
{
    /**
     * @param  list<CourseImportChunk>  $chunks
     */
    public function assertCanProcess(CourseImportPreparedDocument $document, array $chunks): void
    {
        $text = html_entity_decode(strip_tags($document->html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $characters = mb_strlen(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));

        $maxCharacters = max(1, (int) config('course_import.limits.max_text_characters', 2_000_000));

        if ($characters > $maxCharacters) {
            throw new CourseImportFailure(
                'document_too_large',
                'Документ слишком большой по объёму текста. Разделите его на части.',
            );
        }

        $maxImages = max(0, (int) config('course_import.limits.max_images', 300));

        if (count($document->images) > $maxImages) {
            throw new CourseImportFailure(
                'too_many_images',
                'В документе слишком много изображений. Загрузите файл меньшего объёма.',
            );
        }

        $maxChunks = max(1, (int) config('course_import.limits.max_chunks', 80));

        if (count($chunks) > $maxChunks) {
            throw new CourseImportFailure(
                'document_too_large',
                'Документ требует слишком много фрагментов обработки. Разделите его на части.',
            );
        }
    }
}
