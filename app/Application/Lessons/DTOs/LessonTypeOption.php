<?php

declare(strict_types=1);

namespace App\Application\Lessons\DTOs;

use App\Domain\Lessons\Enums\LessonTypeKind;

/**
 * Тип урока из справочника — элемент списка для выбора в интерфейсе.
 *
 * `title`/`description` уже локализованы на момент сборки
 * (текущая локаль → `app.fallback_locale` → первая доступная).
 *
 * `nextLessonThreshold` — базовый порог допуска к следующему уроку, доля
 * `0..1` (`lesson_types.next_lesson_threshold`). Полезен фронту, чтобы
 * показать требование типа урока и предпросмотр порога курса
 * (`base(type) × threshold_multipler`, docs/course-api-spec.md §0.6).
 *
 * `kind` — занятие (`session`) или задание (`assignment`).
 */
final readonly class LessonTypeOption
{
    public function __construct(
        public int $id,
        public string $code,
        public LessonTypeKind $kind,
        public ?string $title,
        public ?string $description,
        public ?string $color,
        public int $sort,
        public float $nextLessonThreshold = 0.0,
    ) {}
}
