<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Ports;

use Illuminate\Http\UploadedFile;

/**
 * Файловая часть импорта. Реализация — локальный диск, поэтому отдаём
 * абсолютные пути для внешних инструментов (poppler, soffice, ZipArchive).
 */
interface CourseImportStorageInterface
{
    public function storeSource(UploadedFile $file, int $userId, string $importId, string $sourceFilename): void;

    public function sourcePath(int $userId, string $importId, string $sourceFilename): string;

    public function workDirectory(int $userId, string $importId): string;

    public function resetWork(int $userId, string $importId): void;

    public function writeWorkFile(int $userId, string $importId, string $relativePath, string $contents): void;

    public function readWorkFile(int $userId, string $importId, string $relativePath): ?string;

    public function deleteWork(int $userId, string $importId): void;

    /**
     * @param  array<int, mixed>  $course
     */
    public function writeFinalCourse(int $userId, string $importId, array $course): void;

    public function readFinalCourse(int $userId, string $importId): ?string;

    public function ensureImagesDirectory(int $userId, string $importId): void;

    public function storeFinalImage(
        int $userId,
        string $importId,
        string $workRelativePath,
        string $finalFilename,
    ): void;

    public function imageExists(int $userId, string $importId, string $filename): bool;

    public function readFinalImage(int $userId, string $importId, string $filename): ?string;

    public function deleteImport(int $userId, string $importId): void;

    /**
     * Создаёт временный zip всего каталога импорта (исходник, manifest.json,
     * course.json, images/; служебный work/ исключается). Возвращает
     * абсолютный путь к zip или null, если импорт пуст/отсутствует.
     */
    public function createArchive(int $userId, string $importId): ?string;

    /**
     * Все папки импортов на диске (включая осиротевшие без manifest.json).
     *
     * @return list<array{userId: int, importId: string, manifestExists: bool, modifiedAt: int}>
     */
    public function scanImportDirectories(): array;
}
