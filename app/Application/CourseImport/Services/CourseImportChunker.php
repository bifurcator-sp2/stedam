<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportChunk;
use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Throwable;

/**
 * Режет подготовленный документ на фрагменты для LLM.
 *
 * DOCX/HTML — по top-level блокам (p, h1, table, ...), PDF — по страницам
 * (не более max_pdf_pages_per_chunk), сохраняя маркеры data-import-page.
 * Границы никогда не разрывают HTML-элемент, кроме патологического случая,
 * когда один блок длиннее лимита.
 */
final class CourseImportChunker
{
    /**
     * @return list<CourseImportChunk>
     */
    public function chunk(CourseImportPreparedDocument $document): array
    {
        $maxChars = max(1000, (int) config('course_import.chunking.max_chars', 12000));

        $segments = in_array($document->format, ['pdf', 'image'], true)
            ? $this->pdfSegments($document, $maxChars)
            : $this->htmlSegments($document);

        if ($segments === []) {
            throw new CourseImportFailure('empty_document', 'В документе не найден материал для курса.');
        }

        $maxPages = (int) config('course_import.chunking.max_pdf_pages_per_chunk', 2);
        $raw = $this->group($segments, $maxChars, $maxPages);

        if ($document->format === 'pdf' && count($document->pdfParts) > 1) {
            $raw = $this->groupByPdfParts($document, $segments, $maxChars, $maxPages);
        }

        $total = count($raw);

        return array_map(
            function (array $chunk, int $index) use ($total): CourseImportChunk {
                return new CourseImportChunk(
                    index: $index + 1,
                    total: $total,
                    html: $chunk['html'],
                    imageIds: $this->imageIds($chunk['html']),
                    pageNumbers: $chunk['pages'],
                    characters: $this->plainCharacters($chunk['html']),
                );
            },
            $raw,
            array_keys($raw),
        );
    }

    /**
     * Делит один чанк на две меньшие части. Используется, если LLM вернула
     * llm_response_truncated: тот же материал просим частями. [] означает,
     * что дальше делить нечего.
     *
     * @return list<CourseImportChunk>
     */
    public function split(CourseImportChunk $chunk): array
    {
        if (trim($chunk->html) === '') {
            return [];
        }

        if ($chunk->pageNumbers !== []) {
            $parts = $this->splitPdfChunk($chunk);

            if ($parts !== []) {
                return $parts;
            }
        }

        return $this->splitHtmlChunk($chunk);
    }

    /**
     * @return list<CourseImportChunk>
     */
    private function splitHtmlChunk(CourseImportChunk $chunk): array
    {
        $parts = $this->splitTopLevelHtml($chunk->html);

        if ($parts === []) {
            return [];
        }

        return array_map(
            fn (string $html): CourseImportChunk => $this->makeChunk($chunk, $html, []),
            $parts,
        );
    }

    /**
     * @return list<CourseImportChunk>
     */
    private function splitPdfChunk(CourseImportChunk $chunk): array
    {
        $dom = $this->parseFragment($chunk->html);
        $root = $this->root($dom);

        if ($root === null) {
            return [];
        }

        $pages = [];

        foreach ($root->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $page = $child->getAttribute('data-import-page');

            if (! ctype_digit($page)) {
                continue;
            }

            $inner = '';

            foreach ($child->childNodes as $innerChild) {
                $html = $dom->saveHTML($innerChild);

                if (is_string($html)) {
                    $inner .= $html;
                }
            }

            $pages[] = ['page' => (int) $page, 'inner' => $inner];
        }

        if ($pages === []) {
            return [];
        }

        if (count($pages) >= 2) {
            $middle = intdiv(count($pages), 2);
            $groups = [
                array_slice($pages, 0, $middle),
                array_slice($pages, $middle),
            ];
            $result = [];

            foreach ($groups as $group) {
                if ($group === []) {
                    continue;
                }

                $html = '';
                $pageNumbers = [];

                foreach ($group as $page) {
                    $html .= '<div data-import-page="'.$page['page'].'">'.$page['inner'].'</div>';
                    $pageNumbers[] = $page['page'];
                }

                $result[] = $this->makeChunk($chunk, $html, $pageNumbers);
            }

            return count($result) >= 2 ? $result : [];
        }

        // Одна страница: делим её содержимое, если внутри есть несколько блоков.
        $parts = $this->splitTopLevelHtml($pages[0]['inner']);

        if ($parts === []) {
            return [];
        }

        $result = [];

        foreach ($parts as $part) {
            $html = '<div data-import-page="'.$pages[0]['page'].'">'.$part.'</div>';
            $result[] = $this->makeChunk($chunk, $html, [$pages[0]['page']]);
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevelHtml(string $html): array
    {
        $dom = $this->parseFragment($html);
        $root = $this->root($dom);

        if ($root === null) {
            return [];
        }

        $nodes = [];

        foreach ($root->childNodes as $child) {
            $node = $this->nodeHtml($dom, $child);

            if ($node !== '') {
                $nodes[] = $node;
            }
        }

        if (count($nodes) < 2) {
            return [];
        }

        $totalLength = 0;

        foreach ($nodes as $node) {
            $totalLength += mb_strlen($node);
        }

        $target = $totalLength / 2;
        $first = [];
        $second = [];
        $firstLength = 0;

        foreach ($nodes as $node) {
            $length = mb_strlen($node);

            if ($second === [] && ($first === [] || $firstLength + $length <= $target)) {
                $first[] = $node;
                $firstLength += $length;
            } else {
                $second[] = $node;
            }
        }

        if ($first === [] || $second === []) {
            return [];
        }

        return [implode('', $first), implode('', $second)];
    }

    private function makeChunk(CourseImportChunk $parent, string $html, array $pageNumbers): CourseImportChunk
    {
        return new CourseImportChunk(
            index: $parent->index,
            total: $parent->total,
            html: $html,
            imageIds: $this->imageIds($html),
            pageNumbers: array_values(array_unique(array_map('intval', $pageNumbers))),
            characters: $this->plainCharacters($html),
        );
    }

    /**
     * @return list<array{html: string, pages: list<int>}>
     */
    private function htmlSegments(CourseImportPreparedDocument $document): array
    {
        $segments = [];

        foreach ($this->topLevelHtml($document->html) as $html) {
            $segments[] = ['html' => $html, 'pages' => []];
        }

        if ($segments === [] && trim($document->html) !== '') {
            $segments[] = ['html' => trim($document->html), 'pages' => []];
        }

        if ($segments === [] && $document->images !== []) {
            $html = '';

            foreach ($document->images as $image) {
                $html .= '<figure><img data-import-image="'.$image->id.'" alt=""></figure>';
            }

            $segments[] = ['html' => $html, 'pages' => []];
        }

        return $segments;
    }

    /**
     * @return list<array{html: string, pages: list<int>}>
     */
    private function pdfSegments(CourseImportPreparedDocument $document, int $maxChars): array
    {
        $dom = $this->parseFragment($document->html);
        $root = $this->root($dom);

        if ($root === null) {
            return $this->htmlSegments($document);
        }

        $segments = [];
        $foundPages = false;

        foreach ($root->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $pageText = $child->getAttribute('data-import-page');

            if (! ctype_digit($pageText)) {
                continue;
            }

            $foundPages = true;
            $page = (int) $pageText;
            $children = [];

            foreach ($child->childNodes as $node) {
                $html = $this->nodeHtml($dom, $node);

                if ($html !== '') {
                    $children[] = $html;
                }
            }

            if ($children === []) {
                $segments[] = ['html' => '', 'pages' => [$page]];

                continue;
            }

            $current = '';
            $currentLength = 0;

            foreach ($children as $piece) {
                $pieceLength = mb_strlen($piece);

                if ($current !== '' && $currentLength + $pieceLength > $maxChars) {
                    $segments[] = ['html' => $current, 'pages' => [$page]];
                    $current = '';
                    $currentLength = 0;
                }

                $current .= $piece;
                $currentLength += $pieceLength;
            }

            if ($current !== '') {
                $segments[] = ['html' => $current, 'pages' => [$page]];
            }
        }

        if (! $foundPages) {
            return $this->htmlSegments($document);
        }

        return $segments;
    }

    /**
     * Группирует сегменты PDF внутри каждой логической части отдельно:
     * чанк не должен пересекать границу части.
     *
     * @param  list<array{html: string, pages: list<int>}>  $segments
     * @return list<array{html: string, pages: list<int>}>
     */
    private function groupByPdfParts(
        CourseImportPreparedDocument $document,
        array $segments,
        int $maxChars,
        int $maxPages,
    ): array {
        $raw = [];

        foreach ($document->pdfParts as $part) {
            $partSegments = array_values(array_filter(
                $segments,
                static function (array $segment) use ($part): bool {
                    foreach ($segment['pages'] as $page) {
                        if ($page >= $part->fromPage && $page <= $part->toPage) {
                            return true;
                        }
                    }

                    return false;
                },
            ));

            if ($partSegments === []) {
                continue;
            }

            foreach ($this->group($partSegments, $maxChars, $maxPages) as $chunk) {
                $raw[] = $chunk;
            }
        }

        return $raw;
    }

    /**
     * @param  list<array{html: string, pages: list<int>}>  $segments
     * @return list<array{html: string, pages: list<int>}>
     */
    private function group(array $segments, int $maxChars, int $maxPages): array
    {
        $chunks = [];
        $html = '';
        $pages = [];
        $length = 0;

        foreach ($segments as $segment) {
            $wrapped = $segment['html'];
            $segmentPages = $segment['pages'];

            if ($segmentPages !== []) {
                $wrapped = '';
                foreach ($segmentPages as $page) {
                    $wrapped .= '<div data-import-page="'.$page.'">'.$segment['html'].'</div>';
                }
            }

            $segmentLength = mb_strlen($wrapped);
            $newPages = array_values(array_unique(array_merge($pages, $segmentPages)));

            $tooLong = $html !== '' && $length + $segmentLength > $maxChars;
            $tooManyPages = $maxPages > 0 && count($newPages) > $maxPages && $html !== '';

            if ($tooLong || $tooManyPages) {
                $chunks[] = ['html' => $html, 'pages' => $pages];
                $html = '';
                $pages = [];
                $length = 0;
            }

            $html .= $wrapped;
            $length += $segmentLength;
            $pages = array_values(array_unique(array_merge($pages, $segmentPages)));
        }

        if ($html !== '') {
            $chunks[] = ['html' => $html, 'pages' => $pages];
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function topLevelHtml(string $html): array
    {
        $dom = $this->parseFragment($html);
        $root = $this->root($dom);

        if ($root === null) {
            return [];
        }

        $segments = [];

        foreach ($root->childNodes as $child) {
            $segment = $this->nodeHtml($dom, $child);

            if ($segment !== '') {
                $segments[] = $segment;
            }
        }

        return $segments;
    }

    private function parseFragment(string $html): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            $dom->loadHTML(
                '<?xml encoding="UTF-8"><div id="course-import-chunk-root">'.mb_scrub($html, 'UTF-8').'</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_COMPACT,
            );
        } catch (Throwable) {
            // Ниже вернётся пустой root и документ обработается как обычный HTML.
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $dom;
    }

    private function root(DOMDocument $dom): ?DOMElement
    {
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[@id="course-import-chunk-root"]');

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $root = $nodes->item(0);

        return $root instanceof DOMElement ? $root : null;
    }

    private function nodeHtml(DOMDocument $dom, DOMNode $node): string
    {
        $html = $dom->saveHTML($node);

        return is_string($html) ? trim($html) : '';
    }

    /**
     * @return list<string>
     */
    private function imageIds(string $html): array
    {
        if (preg_match_all('/data-import-image="([^"]+)"/', $html, $matches) === false) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    private function plainCharacters(string $html): int
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strlen(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    }
}
