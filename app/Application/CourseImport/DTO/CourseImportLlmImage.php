<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

/**
 * Готовое к отправке изображение: data URI собирается из mime и base64.
 */
final readonly class CourseImportLlmImage
{
    public function __construct(
        public string $key,
        public string $label,
        public string $mime,
        public string $base64,
    ) {}
}
