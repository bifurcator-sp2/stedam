<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

use InvalidArgumentException;

/**
 * Рендер страницы PDF для vision-модели (не попадает в итоговые images/).
 */
final readonly class CourseImportPreparedPage
{
    public function __construct(
        public int $page,
        public string $path,
        public string $mime = 'image/jpeg',
    ) {
        if ($page < 1 || $path === '') {
            throw new InvalidArgumentException('Invalid prepared page.');
        }
    }

    /**
     * @return array{page: int, path: string, mime: string}
     */
    public function toArray(): array
    {
        return [
            'page' => $this->page,
            'path' => $this->path,
            'mime' => $this->mime,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            page: (int) ($data['page'] ?? 0),
            path: (string) ($data['path'] ?? ''),
            mime: (string) ($data['mime'] ?? 'image/jpeg'),
        );
    }
}
