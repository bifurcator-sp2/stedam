<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Storage;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Единое место, где строится путь импорта. Два уровня: user_id/import_id;
 * import_id — UUID, user_id — целое положительное. Это исключает обход
 * каталогов через идентификаторы.
 */
final readonly class CourseImportStoragePaths
{
    public function __construct(
        private string $disk,
        private string $root,
    ) {
        $this->assertDisk($disk);
    }

    public function disk(): string
    {
        return $this->disk;
    }

    public function root(): string
    {
        return trim($this->root, '/');
    }

    public function importDirectory(int $userId, string $importId): string
    {
        $this->assertUserId($userId);
        $this->assertImportId($importId);

        return $this->root().'/'.$userId.'/'.$importId;
    }

    public function manifestPath(int $userId, string $importId): string
    {
        return $this->importDirectory($userId, $importId).'/manifest.json';
    }

    public function workDirectory(int $userId, string $importId): string
    {
        return $this->importDirectory($userId, $importId).'/work';
    }

    public function imagesDirectory(int $userId, string $importId): string
    {
        return $this->importDirectory($userId, $importId).'/images';
    }

    /**
     * Абсолютный путь на локальном диске (нужен poppler/soffice/ZipArchive).
     */
    public function absolute(string $relativePath): string
    {
        return Storage::disk($this->disk)->path($relativePath);
    }

    public function assertImportId(string $importId): void
    {
        if (! Str::isUuid($importId)) {
            throw new InvalidArgumentException('Import id must be a UUID.');
        }
    }

    public function assertUserId(int $userId): void
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('User id must be positive.');
        }
    }

    public function assertSafeRelativePath(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);

        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || str_contains($normalized, "\0")
            || in_array('..', explode('/', $normalized), true)
        ) {
            throw new InvalidArgumentException('Unsafe relative path.');
        }
    }

    public function assertSafeFilename(string $filename): void
    {
        if (
            $filename === ''
            || $filename === '.'
            || $filename === '..'
            || str_contains($filename, '/')
            || str_contains($filename, '\\')
            || str_contains($filename, "\0")
        ) {
            throw new InvalidArgumentException('Unsafe filename.');
        }
    }

    private function assertDisk(string $disk): void
    {
        if ($disk === '') {
            throw new InvalidArgumentException('Course import disk is not configured.');
        }
    }
}
