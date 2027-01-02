<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\ValueObjects;

use App\Domain\CourseImport\Enums\CourseImportStage;
use InvalidArgumentException;
use Throwable;

/**
 * Прогресс этапа. Проценты — эвристика для прогресс-бара, не контракт
 * точного времени.
 */
final readonly class CourseImportProgress
{
    public function __construct(
        public CourseImportStage $stage,
        public int $current = 0,
        public int $total = 0,
    ) {
        if ($current < 0 || $total < 0 || $current > max($total, 0) && $current > 0) {
            // current > total допускается только когда total ещё неизвестен
            // при stage=preparing/estimating, но не при generating.
            if ($stage === CourseImportStage::Generating) {
                throw new InvalidArgumentException('Generating progress cannot exceed total.');
            }
        }
    }

    public function percent(): int
    {
        return match ($this->stage) {
            CourseImportStage::Preparing => 5,
            CourseImportStage::Estimating => 10,
            CourseImportStage::Finalizing => 95,
            CourseImportStage::Generating => $this->total <= 0
                ? 10
                : max(10, min(90, 10 + (int) floor(($this->current / $this->total) * 80))),
        };
    }

    /**
     * @return array{stage: string, current: int, total: int, percent: int}
     */
    public function toArray(): array
    {
        return [
            'stage' => $this->stage->value,
            'current' => $this->current,
            'total' => $this->total,
            'percent' => $this->percent(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        try {
            $stage = CourseImportStage::from((string) ($data['stage'] ?? ''));
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Invalid progress stage.', 0, $e);
        }

        return new self(
            stage: $stage,
            current: (int) ($data['current'] ?? 0),
            total: (int) ($data['total'] ?? 0),
        );
    }
}
