<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\ValueObjects;

use InvalidArgumentException;

/**
 * Итог успешного импорта. course.json и картинки лежат рядом с манифестом.
 */
final readonly class CourseImportResult
{
    /**
     * @param  list<CourseImportLessonMeta>  $lessons
     * @param  list<string>  $warnings
     * @param  list<string>  $comments
     */
    public function __construct(
        public int $lessonCount,
        public int $blockCount,
        public int $imageCount,
        public array $lessons,
        public array $warnings = [],
        public array $comments = [],
    ) {
        if ($lessonCount < 1 || $blockCount < 1 || $imageCount < 0) {
            throw new InvalidArgumentException('Invalid course result counts.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lessons' => $this->lessonCount,
            'blocks' => $this->blockCount,
            'images' => $this->imageCount,
            'lessons_meta' => array_map(
                static fn (CourseImportLessonMeta $meta): array => $meta->toArray(),
                $this->lessons,
            ),
            'warnings' => $this->warnings,
            'comments' => $this->comments,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $lessons = $data['lessons_meta'] ?? [];

        if (! is_array($lessons)) {
            throw new InvalidArgumentException('Result lessons_meta must be an array.');
        }

        $warnings = $data['warnings'] ?? [];

        if (! is_array($warnings)) {
            throw new InvalidArgumentException('Result warnings must be an array.');
        }

        $comments = $data['comments'] ?? [];

        if (! is_array($comments)) {
            throw new InvalidArgumentException('Result comments must be an array.');
        }

        return new self(
            lessonCount: (int) ($data['lessons'] ?? 0),
            blockCount: (int) ($data['blocks'] ?? 0),
            imageCount: (int) ($data['images'] ?? 0),
            lessons: array_map(
                static function (mixed $meta): CourseImportLessonMeta {
                    if (! is_array($meta)) {
                        throw new InvalidArgumentException('Lesson meta must be an object.');
                    }

                    return CourseImportLessonMeta::fromArray($meta);
                },
                array_values($lessons),
            ),
            warnings: array_values(array_filter(
                $warnings,
                static fn (mixed $warning): bool => is_string($warning) && $warning !== '',
            )),
            comments: array_values(array_filter(
                $comments,
                static fn (mixed $comment): bool => is_string($comment) && $comment !== '',
            )),
        );
    }
}
