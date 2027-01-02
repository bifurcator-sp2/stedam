<?php

declare(strict_types=1);

namespace App\Jobs\CourseImport;

use App\Application\CourseImport\Actions\FailCourseImportAction;
use App\Application\CourseImport\Actions\ProcessCourseImportAction;
use App\Domain\CourseImport\Exceptions\CourseImportCanceled;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Генерация курса после согласования оценки. Один проход по всем чанкам;
 * прогресс сохраняется в manifest, чтобы фронт видел текущий этап.
 */
final class ProcessCourseImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // Большие PDF (500+ страниц) обрабатываются одним курсом долго:
    // оставляем запас на 4 часа. При нескольких queue-worker
    // REDIS_QUEUE_RETRY_AFTER должен быть больше этого таймаута.
    public int $timeout = 14400;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $userId,
        public readonly string $importId,
    ) {}

    public function handle(ProcessCourseImportAction $action): void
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
