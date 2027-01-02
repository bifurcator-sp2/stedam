<?php

declare(strict_types=1);

namespace App\Application\AI\DTO;

/**
 * Нормализованный ответ чат-модели.
 */
final readonly class ChatResponse
{
    public function __construct(
        public string $content,
        public string $provider,
        public string $model,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $totalTokens = 0,
        public ?string $finishReason = null,
    ) {}
}
