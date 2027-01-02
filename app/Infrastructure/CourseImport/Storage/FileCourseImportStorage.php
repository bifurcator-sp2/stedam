<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Storage;

use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use FilesystemIterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * Файлы импорта на локальном диске:
 * courses_import/{user_id}/{import_id}/{source,manifest.json,work/,course.json,images/}.
 */
final readonly class FileCourseImportStorage implements CourseImportStorageInterface
{
    public function __construct(private CourseImportStoragePaths $paths) {}

    public function storeSource(UploadedFile $file, int $userId, string $importId, string $sourceFilename): void
    {
        $this->paths->assertSafeFilename($sourceFilename);

        $directory = $this->paths->importDirectory($userId, $importId);
        $disk = Storage::disk($this->paths->disk());
        $disk->makeDirectory($directory);

        if ($disk->putFileAs($directory, $file, $sourceFilename) === false) {
            throw new RuntimeException('Cannot store course import source file.');
        }
    }

    public function sourcePath(int $userId, string $importId, string $sourceFilename): string
    {
        $this->paths->assertSafeFilename($sourceFilename);

        return $this->paths->absolute($this->paths->importDirectory($userId, $importId).'/'.$sourceFilename);
    }

    public function workDirectory(int $userId, string $importId): string
    {
        $directory = $this->paths->workDirectory($userId, $importId);
        Storage::disk($this->paths->disk())->makeDirectory($directory);

        return $this->paths->absolute($directory);
    }

    public function resetWork(int $userId, string $importId): void
    {
        $disk = Storage::disk($this->paths->disk());
        $directory = $this->paths->workDirectory($userId, $importId);
        $disk->deleteDirectory($directory);
        $disk->makeDirectory($directory);
    }

    public function writeWorkFile(int $userId, string $importId, string $relativePath, string $contents): void
    {
        $this->paths->assertSafeRelativePath($relativePath);

        $path = $this->paths->workDirectory($userId, $importId).'/'.$relativePath;
        $this->atomicWrite($path, $contents);
    }

    public function readWorkFile(int $userId, string $importId, string $relativePath): ?string
    {
        $this->paths->assertSafeRelativePath($relativePath);

        $contents = Storage::disk($this->paths->disk())
            ->get($this->paths->workDirectory($userId, $importId).'/'.$relativePath);

        return is_string($contents) ? $contents : null;
    }

    public function deleteWork(int $userId, string $importId): void
    {
        Storage::disk($this->paths->disk())->deleteDirectory($this->paths->workDirectory($userId, $importId));
    }

    public function writeFinalCourse(int $userId, string $importId, array $course): void
    {
        $json = json_encode(
            $course,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        $this->atomicWrite($this->paths->importDirectory($userId, $importId).'/course.json', $json);
    }

    public function readFinalCourse(int $userId, string $importId): ?string
    {
        $contents = Storage::disk($this->paths->disk())->get(
            $this->paths->importDirectory($userId, $importId).'/course.json',
        );

        return is_string($contents) ? $contents : null;
    }

    public function ensureImagesDirectory(int $userId, string $importId): void
    {
        Storage::disk($this->paths->disk())
            ->makeDirectory($this->paths->imagesDirectory($userId, $importId));
    }

    public function storeFinalImage(
        int $userId,
        string $importId,
        string $workRelativePath,
        string $finalFilename,
    ): void {
        $this->paths->assertSafeRelativePath($workRelativePath);
        $this->paths->assertSafeFilename($finalFilename);

        $source = $this->paths->absolute(
            $this->paths->workDirectory($userId, $importId).'/'.$workRelativePath,
        );

        if (! is_file($source)) {
            throw new RuntimeException('Extracted image is missing in work directory.');
        }

        $imagesDirectory = $this->paths->imagesDirectory($userId, $importId);
        Storage::disk($this->paths->disk())->makeDirectory($imagesDirectory);

        $destination = $this->paths->absolute($imagesDirectory.'/'.$finalFilename);
        $temporary = $destination.'.tmp.'.Str::random(8);

        if (! @copy($source, $temporary)) {
            throw new RuntimeException('Cannot copy course image.');
        }

        if (! @rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot store course image.');
        }
    }

    public function imageExists(int $userId, string $importId, string $filename): bool
    {
        $this->paths->assertSafeFilename($filename);

        return Storage::disk($this->paths->disk())->exists(
            $this->paths->imagesDirectory($userId, $importId).'/'.$filename,
        );
    }

    public function readFinalImage(int $userId, string $importId, string $filename): ?string
    {
        $this->paths->assertSafeFilename($filename);

        $contents = Storage::disk($this->paths->disk())->get(
            $this->paths->imagesDirectory($userId, $importId).'/'.$filename,
        );

        return is_string($contents) ? $contents : null;
    }

    public function deleteImport(int $userId, string $importId): void
    {
        $directory = $this->paths->importDirectory($userId, $importId);
        Storage::disk($this->paths->disk())->deleteDirectory($directory);
    }

    public function createArchive(int $userId, string $importId): ?string
    {
        $source = $this->paths->absolute($this->paths->importDirectory($userId, $importId));

        if (! is_dir($source)) {
            return null;
        }

        $items = [];
        $root = rtrim($source, DIRECTORY_SEPARATOR);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                continue;
            }

            $relative = str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                substr($item->getPathname(), strlen($root) + 1),
            );

            if ($relative === 'work' || str_starts_with($relative, 'work/')) {
                continue;
            }

            $items[$relative] = $item;
        }

        ksort($items);

        if ($items === []) {
            return null;
        }

        $archivePath = tempnam(sys_get_temp_dir(), 'course_import_archive_');

        if ($archivePath === false) {
            throw new RuntimeException('Cannot create temporary course import archive.');
        }

        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($archivePath);
            throw new RuntimeException('Cannot create course import zip archive.');
        }

        foreach ($items as $relative => $item) {
            $entry = $importId.'/'.$relative;

            if ($item->isDir()) {
                $zip->addEmptyDir($entry);
            } else {
                $zip->addFile($item->getPathname(), $entry);
            }
        }

        if (! $zip->close()) {
            @unlink($archivePath);
            throw new RuntimeException('Cannot write course import zip archive.');
        }

        return $archivePath;
    }

    public function scanImportDirectories(): array
    {
        $disk = Storage::disk($this->paths->disk());
        $root = $this->paths->root();

        if (! $disk->directoryExists($root)) {
            return [];
        }

        $result = [];

        foreach ($disk->directories($root) as $userDirectory) {
            $userIdPart = basename($userDirectory);

            if (! ctype_digit($userIdPart) || (int) $userIdPart < 1) {
                continue;
            }

            foreach ($disk->directories($userDirectory) as $importDirectory) {
                $importId = basename($importDirectory);

                if (! Str::isUuid($importId)) {
                    continue;
                }

                $absolute = $this->paths->absolute($importDirectory);
                $modifiedAt = @filemtime($absolute);

                $result[] = [
                    'userId' => (int) $userIdPart,
                    'importId' => $importId,
                    'manifestExists' => $disk->exists($importDirectory.'/manifest.json'),
                    'modifiedAt' => is_int($modifiedAt) ? $modifiedAt : 0,
                ];
            }
        }

        return $result;
    }

    private function atomicWrite(string $relativePath, string $contents): void
    {
        $disk = Storage::disk($this->paths->disk());
        $disk->makeDirectory(dirname($relativePath));

        $absolute = $this->paths->absolute($relativePath);
        $directory = dirname($absolute);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create course import directory.');
        }

        $temporary = $absolute.'.tmp.'.Str::random(8);

        if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write course import file.');
        }

        if (! @rename($temporary, $absolute)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot replace course import file.');
        }
    }
}
