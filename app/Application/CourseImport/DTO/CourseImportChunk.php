<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

use InvalidArgumentException;

/**
 * Фрагмент исходника для одного вызова LLM. Порядок уроков и блоков
 * определяется естественным порядком массивов; chunkIndex нужен только
 * для прогресса и подсказки модели про продолжение.
 */
final readonly class CourseImportChunk
{
    /**
     * @param  list<string>  $imageIds
     * @param  list<int>  $pageNumbers
     */
    public function __construct(
        public int $index,
        public int $total,
        public string $html,
        public array $imageIds = [],
        public array $pageNumbers = [],
        public int $characters = 0,
    ) {
        if ($index < 1 || $total < 1 || $index > $total) {
            throw new InvalidArgumentException('Invalid chunk numbering.');
        }
    }
}
