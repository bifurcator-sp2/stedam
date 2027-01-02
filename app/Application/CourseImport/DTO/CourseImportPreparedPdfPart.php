<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

use InvalidArgumentException;

/**
 * Логическая часть PDF для предварительного разбиения. Границы частей
 * задаются закладками/оглавлением PDF или блоками страниц; части одной
 * книги обрабатываются в рамках одного курса.
 */
final readonly class CourseImportPreparedPdfPart
{
    public function __construct(
        public int $index,
        public int $fromPage,
        public int $toPage,
        public ?string $title = null,
    ) {
        if ($index < 1 || $fromPage < 1 || $toPage < $fromPage) {
            throw new InvalidArgumentException('Invalid PDF part range.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'from_page' => $this->fromPage,
            'to_page' => $this->toPage,
            'title' => $this->title,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            index: (int) ($data['index'] ?? 0),
            fromPage: (int) ($data['from_page'] ?? 0),
            toPage: (int) ($data['to_page'] ?? 0),
            title: is_string($data['title'] ?? null) ? $data['title'] : null,
        );
    }
}
