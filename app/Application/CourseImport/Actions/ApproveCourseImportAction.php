<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;
use App\Domain\CourseImport\ValueObjects\CourseImportError;
use App\Jobs\CourseImport\ProcessCourseImportJob;
use InvalidArgumentException;
use Throwable;

/**
 * Согласование оценки: estimate_ready → processing + задача генерации.
 */
final readonly class ApproveCourseImportAction
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private Clock $clock,
    ) {}

    public function execute(int $userId, string $importId, ?string $instructions = null): CourseImport
    {
        $now = $this->clock->now();
        $instructions = $this->normalizeInstructions($instructions);

        $updated = $this->imports->update(
            $userId,
            $importId,
            static function (CourseImport $import) use ($now, $instructions): CourseImport {
                if ($import->isExpired($now)) {
                    throw new CourseImportExpired('Import has expired.');
                }

                $import->approve($now, $instructions);

                return $import;
            },
        );

        try {
            ProcessCourseImportJob::dispatch($userId, $importId);
        } catch (Throwable $e) {
            $this->imports->update(
                $userId,
                $importId,
                static function (CourseImport $current) use ($now): CourseImport {
                    if ($current->status() === CourseImportStatus::Processing) {
                        $current->markFailed(
                            new CourseImportError(
                                'queue_dispatch_failed',
                                'Не удалось поставить задачу генерации в очередь. Попробуйте позже.',
                            ),
                            $now,
                        );
                    }

                    return $current;
                },
            );

            throw $e;
        }

        return $updated;
    }

    private function normalizeInstructions(?string $instructions): ?string
    {
        if ($instructions === null) {
            return null;
        }

        $instructions = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $instructions)
            ?? $instructions;
        $instructions = trim($instructions);

        if (mb_strlen($instructions) > (int) config('course_import.instructions.max_chars', 2000)) {
            throw new InvalidArgumentException('Course import instructions are too long.');
        }

        return $instructions === '' ? null : $instructions;
    }
}
