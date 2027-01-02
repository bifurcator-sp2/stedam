<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Enums;

/**
 * Тип урока. session/assignment совпадают с LessonTypeKind существующего
 * домена (занятие/задание), чтобы позже не пришлось переводить словарь при
 * интеграции. title — внутренний маркер ответа LLM для титульного листа:
 * CourseImportDraftNormalizer переносит его блоки в первый обычный урок,
 * поэтому в готовом результате kind=title не появляется.
 */
enum CourseImportLessonKind: string
{
    case Session = 'session';
    case Assignment = 'assignment';
    case Title = 'title';
}
