<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Ports;

use App\Application\CourseImport\DTO\CourseImportInstructionFilterRequest;

/**
 * Семантический фильтр дополнительных указаний: оставляет только части
 * инструкций, относящиеся к извлечению и сборке курса.
 */
interface CourseImportInstructionFilterInterface
{
    /**
     * Возвращает очищенные указания или null, если релевантных частей нет.
     *
     * @throws \Throwable если вызов модели или разбор ответа не удались
     */
    public function filter(CourseImportInstructionFilterRequest $request): ?string;
}
