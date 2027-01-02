<?php

declare(strict_types=1);

namespace App\Jobs\CourseImport;

use App\Application\CourseImport\Actions\EstimateCourseImportAction;
use App\Application\CourseImport\Actions\FailCourseImportAction;
use App\Domain\CourseImport\Exceptions\CourseImportCanceled;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Дешёвая оценка импорта. Выполняется один раз: при ошибке импорт
 * переводится в failed, пользователь загружает файл заново.
 */
final class EstimateCourseImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // Большой PDF может долго извлекаться и разбиваться на части.
    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $userId,
        public readonly string $importId,
    ) {}

    public function handle(EstimateCourseImportAction $action): void
    {
        try {
            $action->execute($this->userId, $this->importId);
        } catch (CourseImportCanceled|CourseImportNotFound) {
            // Импорт отменили или удалили во время работы.
        }
    }

    public function failed(Throwable $exception): void
    {
        app(FailCourseImportAction::class)->execute($this->userId, $this->importId, $exception);
    }
}
