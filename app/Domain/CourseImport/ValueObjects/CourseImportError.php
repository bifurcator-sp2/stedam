<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\ValueObjects;

use InvalidArgumentException;

final readonly class CourseImportError
{
    public function __construct(
        public string $code,
        public string $message,
    ) {
        if ($code === '' || $message === '') {
            throw new InvalidArgumentException('Error code and message are required.');
        }
    }

    /**
     * @return array{code: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            code: (string) ($data['code'] ?? 'unknown_error'),
            message: (string) ($data['message'] ?? 'Unknown import error.'),
        );
    }
}
