<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportPreparedPdfPart;
use InvalidArgumentException;

/**
 * Строит логические части PDF по закладкам/оглавлению (страницы из outline)
 * с ограничением maxPartPages. Если закладок нет, режет по страницам.
 *
 * Части нужны для управления большими документами: границы частей
 * используются при нарезке на чанки, при этом итог — один курс.
 */
final readonly class PdfPartPlanner
{
    /**
     * @param  list<array{page:int, title?:string|null}>  $outline
     * @return list<CourseImportPreparedPdfPart>
     */
    public function plan(int $pageCount, array $outline, int $maxPartPages): array
    {
        if ($pageCount < 1) {
            throw new InvalidArgumentException('PDF page count must be positive.');
        }

        $maxPartPages = max(1, $maxPartPages);

        if ($pageCount <= $maxPartPages) {
            return [
                new CourseImportPreparedPdfPart(
                    index: 1,
                    fromPage: 1,
                    toPage: $pageCount,
                    title: $this->titleAt($outline, 1),
                ),
            ];
        }

        /** @var array<int, string|null> $titles */
        $titles = [];

        foreach ($outline as $entry) {
            $page = $entry['page'] ?? null;

            if (! is_int($page) || $page < 1 || $page > $pageCount) {
                continue;
            }

            if (! array_key_exists($page, $titles)) {
                $title = $entry['title'] ?? null;
                $titles[$page] = is_string($title) && trim($title) !== '' ? trim($title) : null;
            }
        }

        $starts = array_merge([1], array_keys($titles));
        $starts = array_values(array_unique(array_map('intval', $starts)));
        sort($starts);

        $pieces = [];

        foreach ($starts as $position => $start) {
            if ($start < 1 || $start > $pageCount) {
                continue;
            }

            $end = $starts[$position + 1] ?? ($pageCount + 1);
            $end = min($pageCount, $end - 1);

            if ($end < $start) {
                continue;
            }

            for ($cursor = $start; $cursor <= $end; $cursor += $maxPartPages) {
                $pieceEnd = min($end, $cursor + $maxPartPages - 1);

                $pieces[] = [
                    'from' => $cursor,
                    'to' => $pieceEnd,
                    'title' => $cursor === $start ? ($titles[$start] ?? null) : null,
                ];
            }
        }

        if ($pieces === []) {
            foreach (array_chunk(range(1, $pageCount), $maxPartPages) as $block) {
                $pieces[] = [
                    'from' => $block[0],
                    'to' => $block[count($block) - 1],
                    'title' => null,
                ];
            }
        }

        $merged = [];
        $current = null;

        foreach ($pieces as $piece) {
            if (
                $current !== null
                && $maxPartPages >= $piece['to'] - $current['from'] + 1
            ) {
                $current['to'] = $piece['to'];

                continue;
            }

            if ($current !== null) {
                $merged[] = $current;
            }

            $current = $piece;
        }

        if ($current !== null) {
            $merged[] = $current;
        }

        $parts = [];

        foreach ($merged as $index => $part) {
            $parts[] = new CourseImportPreparedPdfPart(
                index: $index + 1,
                fromPage: $part['from'],
                toPage: $part['to'],
                title: $part['title'],
            );
        }

        return $parts;
    }

    /**
     * @param  list<array{page:int, title?:string|null}>  $outline
     */
    private function titleAt(array $outline, int $page): ?string
    {
        foreach ($outline as $entry) {
            if (($entry['page'] ?? null) === $page) {
                $title = $entry['title'] ?? null;

                return is_string($title) && trim($title) !== '' ? trim($title) : null;
            }
        }

        return null;
    }
}
