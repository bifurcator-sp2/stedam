<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\ValueObjects;

use App\Domain\CourseImport\Enums\CourseImportLessonKind;
use InvalidArgumentException;
use Throwable;

/**
 * Метаданные урока, которые нельзя положить в course.json: сам course.json
 * по контракту — массив уроков, каждый урок — массив блоков.
 */
final readonly class CourseImportLessonMeta
{
    public function __construct(
        public ?string $title,
        public CourseImportLessonKind $kind,
        public int $blockCount,
    ) {
        if ($blockCount < 1) {
            throw new InvalidArgumentException('Lesson must contain at least one block.');
        }
    }

    /**
     * @return array{title: string|null, kind: string, blocks: int}
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'kind' => $this->kind->value,
            'blocks' => $this->blockCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        try {
            $kind = CourseImportLessonKind::from((string) ($data['kind'] ?? ''));
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Invalid lesson kind.', 0, $e);
        }

        $title = $data['title'] ?? null;

        return new self(
            title: is_string($title) && trim($title) !== '' ? $title : null,
            kind: $kind,
            blockCount: (int) ($data['blocks'] ?? 0),
        );
    }
}
