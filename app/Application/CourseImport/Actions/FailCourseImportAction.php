<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Services\CourseImportFailureMapper;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Переводит active-импорт в failed. Отменённый/удалённый импорт не
 * перезаписывается; удалённый — просто игнорируется.
 */
final readonly class FailCourseImportAction
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportFailureMapper $failureMapper,
        private Clock $clock,
    ) {}

    public function execute(int $userId, string $importId, Throwable $exception): void
    {
        try {
            $marked = false;

            $this->imports->update(
                $userId,
                $importId,
                function (CourseImport $import) use ($exception, &$marked) {
                    if (! in_array($import->status(), [
                        CourseImportStatus::Estimating,
                        CourseImportStatus::Processing,
                    ], true)) {
                        return $import;
                    }

                    $import->markFailed($this->failureMapper->map($exception), $this->clock->now());
                    $marked = true;

                    return $import;
                },
            );

            if ($marked) {
                Log::warning('Course import failed', [
                    'user_id' => $userId,
                    'import_id' => $importId,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);
            }
        } catch (CourseImportNotFound) {
            // Импорт удалили, пока задача шла.
        } catch (Throwable $logException) {
            Log::error('Failed to mark course import as failed', [
                'user_id' => $userId,
                'import_id' => $importId,
                'error' => $logException->getMessage(),
            ]);
        }
    }
}
