<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\ValueObjects;

use InvalidArgumentException;

/**
 * Наблюдаемые характеристики исходника после извлечения.
 */
final readonly class CourseImportSourceStats
{
    public function __construct(
        public int $pages,
        public int $characters,
        public int $images,
        public int $pageImages,
        public int $chunks,
    ) {
        if ($pages < 0 || $characters < 0 || $images < 0 || $pageImages < 0 || $chunks < 0) {
            throw new InvalidArgumentException('Source stats cannot be negative.');
        }
    }

    /**
     * @return array{pages: int, characters: int, images: int, page_images: int, chunks: int}
     */
    public function toArray(): array
    {
        return [
            'pages' => $this->pages,
            'characters' => $this->characters,
            'images' => $this->images,
            'page_images' => $this->pageImages,
            'chunks' => $this->chunks,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            pages: self::int($data, 'pages'),
            characters: self::int($data, 'characters'),
            images: self::int($data, 'images'),
            pageImages: self::int($data, 'page_images'),
            chunks: self::int($data, 'chunks'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function int(array $data, string $key): int
    {
        if (! is_int($data[$key] ?? null)) {
            throw new InvalidArgumentException("Source stats field [{$key}] must be an integer.");
        }

        return $data[$key];
    }
}
