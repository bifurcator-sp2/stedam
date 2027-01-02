<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Ports;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;

interface CourseImportDocumentPreparerInterface
{
    /**
     * Извлекает документ в workDir (картинки/страницы пишутся в work
     * реализацией) и возвращает нормализованное представление. prepared.json
     * сохраняет вызывающий код через save().
     */
    public function prepare(string $sourcePath, string $extension, string $workDir): CourseImportPreparedDocument;

    public function save(string $workDir, CourseImportPreparedDocument $document): void;

    public function load(string $workDir): ?CourseImportPreparedDocument;
}
