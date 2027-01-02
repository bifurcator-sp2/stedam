<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\CourseImport\Services\CourseImportCleaner;
use Illuminate\Console\Command;

/**
 * Ежедневная очистка приватных импортов курсов старше retention_days (7).
 * Манифест/исходник/course.json/images/work удаляются целиком.
 */
final class CleanupCourseImportsCommand extends Command
{
    protected $signature = 'courses-imports:cleanup
                            {--dry-run : Только показать, сколько папок будет удалено}';

    protected $description = 'Удаляет папки импортов курсов старше 7 дней';

    public function handle(CourseImportCleaner $cleaner): int
    {
        $stats = $cleaner->execute((bool) $this->option('dry-run'));

        $this->info(sprintf(
            'Импорты курсов: просканировано %d, удалено %d, сохранено %d%s',
            $stats['scanned'],
            $stats['deleted'],
            $stats['skipped'],
            $stats['dry_run'] ? ' (dry-run)' : '',
        ));

        return self::SUCCESS;
    }
}
