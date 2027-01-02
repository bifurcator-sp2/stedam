<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;

/**
 * Немедленное удаление папки импорта. Активную задачу сначала помечаем
 * canceled, чтобы она не пыталась финализировать результат.
 */
final readonly class DeleteCourseImportAction
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportStorageInterface $storage,
        private Clock $clock,
    ) {}

    public function execute(int $userId, string $importId): void
    {
        $import = $this->imports->find($userId, $importId);

        if ($import === null) {
            throw new CourseImportNotFound('Course import not found.');
        }

        if (! $import->status()->isTerminal()) {
            $now = $this->clock->now();

            $this->imports->update(
                $userId,
                $importId,
                static function (CourseImport $current) use ($now): CourseImport {
                    $current->cancel($now);

                    return $current;
                },
            );
        }

        $this->storage->deleteImport($userId, $importId);
        $this->imports->delete($userId, $importId);
    }
}
