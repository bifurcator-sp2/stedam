<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Enums;

/**
 * Этап работы внутри status (для прогресса импорта).
 */
enum CourseImportStage: string
{
    case Preparing = 'preparing';
    case Estimating = 'estimating';
    case Generating = 'generating';
    case Finalizing = 'finalizing';
}
