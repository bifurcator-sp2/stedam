<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Enums;

/**
 * Жизненный цикл импорта.
 *
 * uploaded -> estimating -> estimate_ready -> processing -> ready
 *                  \             \              \-> failed
 *                   \-------------+--------------> canceled
 *
 * Терминальные: ready, failed, canceled. Их манифест живёт до истечения
 * срока хранения и удаляется командой очистки.
 */
enum CourseImportStatus: string
{
    case Uploaded = 'uploaded';
    case Estimating = 'estimating';
    case EstimateReady = 'estimate_ready';
    case Processing = 'processing';
    case Ready = 'ready';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Ready, self::Failed, self::Canceled], true);
    }

    public function canCancel(): bool
    {
        return in_array($this, [
            self::Uploaded,
            self::Estimating,
            self::EstimateReady,
            self::Processing,
        ], true);
    }
}
