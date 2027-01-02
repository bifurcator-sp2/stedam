<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Storage;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Манифест импорта как JSON-файл. Запись атомарная (tmp + rename),
 * изменение — под распределённой блокировкой Cache::lock.
 */
final readonly class FileCourseImportRepository implements CourseImportRepositoryInterface
{
    public function __construct(private CourseImportStoragePaths $paths) {}

    public function find(int $userId, string $importId): ?CourseImport
    {
        $disk = Storage::disk($this->paths->disk());
        $path = $this->paths->manifestPath($userId, $importId);

        if (! $disk->exists($path)) {
            return null;
        }

        $contents = $disk->get($path);

        if (! is_string($contents)) {
            return null;
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($data)) {
                throw new RuntimeException('Manifest is not a JSON object.');
            }

            return CourseImport::fromArray($data);
        } catch (Throwable $e) {
            Log::warning('Course import manifest is unreadable', [
                'user_id' => $userId,
                'import_id' => $importId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function listForUser(int $userId): array
    {
        $this->paths->assertUserId($userId);

        $disk = Storage::disk($this->paths->disk());
        $userDirectory = $this->paths->root().'/'.$userId;

        if (! $disk->directoryExists($userDirectory)) {
            return [];
        }

        $imports = [];

        foreach ($disk->directories($userDirectory) as $directory) {
            $importId = basename($directory);

            if (! Str::isUuid($importId)) {
                continue;
            }

            $import = $this->find($userId, $importId);

            if ($import !== null) {
                $imports[] = $import;
            }
        }

        return $imports;
    }

    public function create(CourseImport $import): void
    {
        $disk = Storage::disk($this->paths->disk());
        $disk->makeDirectory($this->paths->importDirectory($import->userId, $import->id));

        $this->save($import);
    }

    public function save(CourseImport $import): void
    {
        $path = $this->paths->manifestPath($import->userId, $import->id);
        $disk = Storage::disk($this->paths->disk());
        $disk->makeDirectory(dirname($path));

        $json = json_encode(
            $import->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        $absolute = $this->paths->absolute($path);
        $temporary = $absolute.'.tmp.'.Str::random(8);

        if (@file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write course import manifest.');
        }

        if (! @rename($temporary, $absolute)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot replace course import manifest.');
        }
    }

    public function update(int $userId, string $importId, callable $mutator): CourseImport
    {
        $this->paths->assertUserId($userId);
        $this->paths->assertImportId($importId);

        try {
            return Cache::lock($this->lockKey($userId, $importId), 30)->block(
                10,
                function () use ($userId, $importId, $mutator): CourseImport {
                    $current = $this->find($userId, $importId);

                    if ($current === null) {
                        throw new CourseImportNotFound('Course import not found.');
                    }

                    $updated = $mutator($current);

                    if (! $updated instanceof CourseImport) {
                        throw new RuntimeException('Course import mutator must return the aggregate.');
                    }

                    $this->save($updated);

                    return $updated;
                },
            );
        } catch (LockTimeoutException $e) {
            Log::warning('Course import lock timeout', [
                'user_id' => $userId,
                'import_id' => $importId,
            ]);

            throw new RuntimeException('Course import is busy, try again later.', 0, $e);
        }
    }

    public function delete(int $userId, string $importId): void
    {
        Storage::disk($this->paths->disk())->delete($this->paths->manifestPath($userId, $importId));
    }

    private function lockKey(int $userId, string $importId): string
    {
        return "course-import:{$userId}:{$importId}";
    }
}
