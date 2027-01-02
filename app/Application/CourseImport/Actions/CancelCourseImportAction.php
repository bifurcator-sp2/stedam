<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;

/**
 * Отмена импорта. Идемпотентна; из ready/failed отменить нельзя.
 */
final readonly class CancelCourseImportAction
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private Clock $clock,
    ) {}

    public function execute(int $userId, string $importId): CourseImport
    {
        $now = $this->clock->now();

        return $this->imports->update(
            $userId,
            $importId,
            static function (CourseImport $import) use ($now): CourseImport {
                if ($import->isExpired($now) && ! $import->status()->isTerminal()) {
                    throw new CourseImportExpired('Import has expired.');
                }

                $import->cancel($now);

                return $import;
            },
        );
    }
}
