<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Ports;

interface CourseImportHtmlSanitizerInterface
{
    /**
     * Оставляет только разрешённый учебный HTML, экранирует текст,
     * убирает скрипты/стили/атрибуты и любые <img> (картинки живут
     * отдельно, в blocks[].images).
     */
    public function sanitize(string $html): string;
}
