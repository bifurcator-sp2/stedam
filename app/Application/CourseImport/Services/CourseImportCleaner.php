<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\Shared\Clock;

/**
 * Удаляет папки импортов старше срока хранения. Манифест — источник
 * expires_at; осиротевшие папки (без/с битым manifest.json) считаем по
 * mtime каталога. Возвращает статистику для команды.
 */
final readonly class CourseImportCleaner
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportStorageInterface $storage,
        private Clock $clock,
    ) {}

    /**
     * @return array{scanned: int, deleted: int, skipped: int, dry_run: bool}
     */
    public function execute(bool $dryRun = false): array
    {
        $now = $this->clock->now();
        $retentionSeconds = max(1, (int) config('course_import.retention_days', 7)) * 86400;
        $cutoff = $now->getTimestamp() - $retentionSeconds;

        $scanned = 0;
        $deleted = 0;
        $skipped = 0;

        foreach ($this->storage->scanImportDirectories() as $entry) {
            $scanned++;

            $import = $entry['manifestExists']
                ? $this->imports->find($entry['userId'], $entry['importId'])
                : null;

            $expired = $import !== null
                ? $import->isExpired($now)
                : ($entry['modifiedAt'] > 0 && $entry['modifiedAt'] <= $cutoff);

            if (! $expired) {
                $skipped++;

                continue;
            }

            if (! $dryRun) {
                $this->storage->deleteImport($entry['userId'], $entry['importId']);
                $this->imports->delete($entry['userId'], $entry['importId']);
            }

            $deleted++;
        }

        return [
            'scanned' => $scanned,
            'deleted' => $deleted,
            'skipped' => $skipped,
            'dry_run' => $dryRun,
        ];
    }
}
