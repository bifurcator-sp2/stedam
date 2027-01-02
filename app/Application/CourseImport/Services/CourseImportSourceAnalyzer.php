<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportChunk;
use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\ValueObjects\CourseImportSourceStats;

/**
 * Статистика исходника и короткие вырезки для дешёвого этапа оценки.
 */
final class CourseImportSourceAnalyzer
{
    /**
     * @param  list<CourseImportChunk>  $chunks
     */
    public function stats(CourseImportPreparedDocument $document, array $chunks): CourseImportSourceStats
    {
        $text = $this->plainText($document->html);

        return new CourseImportSourceStats(
            pages: $document->pageCount,
            characters: mb_strlen($text),
            images: count($document->images),
            pageImages: count($document->pages),
            chunks: count($chunks),
        );
    }

    /**
     * @return list<array{label: string, text: string}>
     */
    public function snippets(CourseImportPreparedDocument $document): array
    {
        $text = trim($this->plainText($document->html));

        if ($text === '') {
            return [];
        }

        $limit = max(300, (int) config('course_import.chunking.excerpt_chars', 6000));
        $length = mb_strlen($text);

        if ($length <= $limit) {
            return [['label' => 'Документ целиком', 'text' => $text]];
        }

        $firstLength = (int) floor($limit * 0.45);
        $lastLength = (int) floor($limit * 0.25);
        $middleLength = max(0, $limit - $firstLength - $lastLength);
        $middleStart = (int) floor(($length - $middleLength) / 2);

        return [
            ['label' => 'Начало', 'text' => mb_substr($text, 0, $firstLength)],
            ['label' => 'Середина', 'text' => mb_substr($text, $middleStart, $middleLength)],
            ['label' => 'Конец', 'text' => mb_substr($text, max(0, $length - $lastLength), $lastLength)],
        ];
    }

    private function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
