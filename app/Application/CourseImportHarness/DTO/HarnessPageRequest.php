<?php

declare(strict_types=1);

namespace App\Application\CourseImportHarness\DTO;

/**
 * Запрос на визуальный разбор одной страницы-скана.
 * imageBinary — данные изображения страницы (png/jpeg/...); harness сам
 * вырезает иллюстрации и сохраняет SVG, но не пишет файлы.
 * instructions — дополнительные указания пользователя к обработке курса,
 * заданные при согласовании оценки.
 */
final readonly class HarnessPageRequest
{
    public function __construct(
        public string $importId,
        public int $userId,
        public string $originalName,
        public int $page,
        public string $imageBinary,
        public string $mime,
        public ?string $instructions = null,
    ) {}
}
