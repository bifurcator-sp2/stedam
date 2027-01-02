<?php

declare(strict_types=1);

namespace App\Application\CourseImportHarness\Ports;

use App\Application\CourseImportHarness\DTO\HarnessPageRequest;
use App\Application\CourseImportHarness\DTO\HarnessPageResult;

/**
 * Отдельный механизм визуального разбора страниц.
 *
 * Реализация решает, какие фрагменты страницы — фотографии/сложные рисунки
 * (растровый кроп), какие — простая графика (SVG), и возвращает готовые
 * байты ассетов. CourseImport только сохраняет их и ссылается на них.
 */
interface CourseImportHarnessInterface
{
    public function analyze(HarnessPageRequest $request): HarnessPageResult;
}
