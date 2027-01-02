<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

use InvalidArgumentException;

/**
 * Извлечённая картинка во временной папке work/. path относителен work/.
 */
final readonly class CourseImportPreparedImage
{
    public function __construct(
        public string $id,
        public string $path,
        public string $mime,
        public ?int $page = null,
        public ?int $width = null,
        public ?int $height = null,
        public int $bytes = 0,
        public ?string $description = null,
        public ?string $legend = null,
        public ?string $role = null,
    ) {
        if ($id === '' || $path === '' || $mime === '') {
            throw new InvalidArgumentException('Prepared image fields cannot be empty.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'path' => $this->path,
            'mime' => $this->mime,
            'page' => $this->page,
            'width' => $this->width,
            'height' => $this->height,
            'bytes' => $this->bytes,
            'description' => $this->description,
            'legend' => $this->legend,
            'role' => $this->role,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            path: (string) ($data['path'] ?? ''),
            mime: (string) ($data['mime'] ?? ''),
            page: isset($data['page']) ? (int) $data['page'] : null,
            width: isset($data['width']) ? (int) $data['width'] : null,
            height: isset($data['height']) ? (int) $data['height'] : null,
            bytes: (int) ($data['bytes'] ?? 0),
            description: is_string($data['description'] ?? null) ? $data['description'] : null,
            legend: is_string($data['legend'] ?? null) ? $data['legend'] : null,
            role: is_string($data['role'] ?? null) ? $data['role'] : null,
        );
    }
}
