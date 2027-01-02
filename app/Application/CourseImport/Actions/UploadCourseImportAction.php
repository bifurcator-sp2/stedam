<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use App\Domain\CourseImport\ValueObjects\CourseImportError;
use App\Jobs\CourseImport\EstimateCourseImportJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Принимает файл, создаёт manifest + приватную папку импорта и ставит
 * задачу оценки. Расширение проверяется ещё в HTTP-валидации; здесь —
 * магические байты и защита от подмены типа.
 */
final readonly class UploadCourseImportAction
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportStorageInterface $storage,
        private Clock $clock,
    ) {}

    /**
     * @param  bool  $dispatchEstimate  false — оценку запустит вызывающий код
     *                                  (синхронный POST /course-imports);
     *                                  true — поставить EstimateCourseImportJob
     *                                  (POST /course-imports/async).
     */
    public function execute(int $userId, UploadedFile $file, bool $dispatchEstimate = true): CourseImport
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => 'Файл не загружен или превышает допустимый размер.',
            ]);
        }

        $originalName = $this->cleanOriginalName($file->getClientOriginalName());
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = (array) config('course_import.uploads.extensions', []);

        if (! in_array($extension, $allowed, true)) {
            throw ValidationException::withMessages([
                'file' => 'Поддерживаются doc, docx, pdf, html и изображения страниц (jpg, jpeg, png, webp, gif, bmp).',
            ]);
        }

        $this->assertMagic($file, $extension);

        $now = $this->clock->now();
        $importId = (string) Str::uuid();
        $sourceFilename = $this->sourceFilename($originalName, $extension);
        $retentionDays = max(1, (int) config('course_import.retention_days', 7));

        $import = CourseImport::create(
            id: $importId,
            userId: $userId,
            originalName: $originalName !== '' ? $originalName : $sourceFilename,
            sourceFilename: $sourceFilename,
            extension: $extension,
            mime: $this->detectMime($file),
            sizeBytes: (int) $file->getSize(),
            sha256: $this->hash($file),
            createdAt: $now,
            expiresAt: $now->modify("+{$retentionDays} days"),
        );

        $this->imports->create($import);

        try {
            $this->storage->storeSource($file, $userId, $importId, $sourceFilename);
            $import->markEstimating($now);
            $this->imports->save($import);
        } catch (Throwable $e) {
            $this->storage->deleteImport($userId, $importId);
            $this->imports->delete($userId, $importId);

            throw $e;
        }

        if ($dispatchEstimate) {
            try {
                EstimateCourseImportJob::dispatch($userId, $importId);
            } catch (Throwable $e) {
                $this->imports->update(
                    $userId,
                    $importId,
                    static function (CourseImport $current) use ($now): CourseImport {
                        if ($current->status()->value === 'estimating') {
                            $current->markFailed(
                                new CourseImportError(
                                    'queue_dispatch_failed',
                                    'Не удалось поставить задачу оценки в очередь. Попробуйте позже.',
                                ),
                                $now,
                            );
                        }

                        return $current;
                    },
                );

                throw new CourseImportFailure(
                    'queue_dispatch_failed',
                    'Не удалось поставить задачу оценки в очередь.',
                    $e,
                );
            }
        }

        return $this->imports->find($userId, $importId) ?? $import;
    }

    private function cleanOriginalName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? $name;
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            return '';
        }

        return mb_substr($name, 0, 180);
    }

    private function sourceFilename(string $originalName, string $extension): string
    {
        if ($originalName === '') {
            return 'source.'.$extension;
        }

        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== $extension) {
            return $originalName.'.'.$extension;
        }

        return $originalName;
    }

    private function assertMagic(UploadedFile $file, string $extension): void
    {
        $path = $file->getRealPath();

        if (! is_string($path) || ! is_readable($path)) {
            throw ValidationException::withMessages(['file' => 'Не удалось прочитать загруженный файл.']);
        }

        $handle = fopen($path, 'rb');
        $head = $handle !== false ? (string) fread($handle, 512) : '';

        if (is_resource($handle)) {
            fclose($handle);
        }

        $imageExtensions = (array) config('course_import.uploads.image_extensions', []);

        if (in_array($extension, $imageExtensions, true)) {
            $info = @getimagesize($path);
            $valid = is_array($info) && (int) $info[0] > 0 && (int) $info[1] > 0;
        } else {
            $valid = match ($extension) {
                'pdf' => str_starts_with($head, '%PDF-'),
                'docx' => str_starts_with($head, "PK\x03\x04"),
                'doc' => str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
                'html', 'htm' => ! str_contains($head, "\0"),
                default => false,
            };
        }

        if (! $valid) {
            throw ValidationException::withMessages([
                'file' => 'Содержимое файла не соответствует его расширению.',
            ]);
        }
    }

    private function detectMime(UploadedFile $file): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file->getRealPath());

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    private function hash(UploadedFile $file): string
    {
        $hash = hash_file('sha256', (string) $file->getRealPath());

        if (! is_string($hash)) {
            throw new CourseImportFailure('file_read_failed', 'Не удалось прочитать загруженный файл.');
        }

        return $hash;
    }
}
