<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

/**
 * Вход семантического фильтра дополнительных указаний пользователя.
 * instructions — исходный текст, полученный при согласовании оценки.
 */
final readonly class CourseImportInstructionFilterRequest
{
    public function __construct(
        public string $importId,
        public int $userId,
        public string $originalName,
        public string $instructions,
    ) {}
}
