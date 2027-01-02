<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Синхронный сценарий фронта: загрузка файла и сразу оценка в ответе.
 *
 * Файл создаётся тем же UploadCourseImportAction, но задача оценки не
 * ставится в очередь: EstimateCourseImportAction выполняется в этом же
 * запросе. При ошибке импорт переводится в failed (FailCourseImportAction)
 * и возвращается вызывающему коду с error/code. Долгий LLM-запрос может
 * занять до нескольких минут; для больших файлов остаётся асинхронный
 * POST /course-imports/async.
 */
final readonly class AnalyzeCourseImportAction
{
    public function __construct(
        private UploadCourseImportAction $upload,
        private EstimateCourseImportAction $estimate,
        private FailCourseImportAction $fail,
        private CourseImportRepositoryInterface $imports,
    ) {}

    public function execute(int $userId, UploadedFile $file): CourseImport
    {
        $import = $this->upload->execute($userId, $file, dispatchEstimate: false);

        try {
            $this->estimate->execute($userId, $import->id);
        } catch (Throwable $e) {
            // Импорт может быть уже удалён/отменён параллельно — FailAction
            // это учитывает; для найденного импорта сохранит failed/error.
            $this->fail->execute($userId, $import->id, $e);
        }

        return $this->imports->find($userId, $import->id)
            ?? throw new CourseImportNotFound('Course import not found.');
    }
}
