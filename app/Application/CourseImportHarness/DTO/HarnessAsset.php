<?php

declare(strict_types=1);

namespace App\Application\CourseImportHarness\DTO;

/**
 * Готовый визуальный ассет страницы: либо растровый кроп (PNG), либо
 * проверенный/санитизированный SVG. Файловое имя и id ему назначит
 * импортер CourseImport при сохранении.
 */
final readonly class HarnessAsset
{
    public function __construct(
        public string $kind,
        public string $binary,
        public string $mime,
        public string $extension,
        public int $page,
        public ?int $width,
        public ?int $height,
        public string $description,
        public ?string $legend,
        public string $role = 'illustration',
        public float $confidence = 1.0,
    ) {}
}
